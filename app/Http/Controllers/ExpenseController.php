<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreExpenseRequest;
use App\Http\Requests\StoreBatchExpenseRequest;
use App\Http\Requests\UpdateExpenseRequest;
use App\Http\Requests\UploadExpenseReceiptRequest;
use App\Models\Expense;
use App\Models\Project;
use App\Services\ActivityLogger;
use App\Services\ReceiptProcessingService;
use App\Traits\HasProjectScope;
use App\Traits\BatchDeletes;
use App\Traits\RespondsWithModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Page;

class ExpenseController extends Controller
{
    use HasProjectScope, BatchDeletes, RespondsWithModel;
    public function index()
    {
        $user = auth()->user();
        return Page::render('Expenses', [
            'expenses' => Expense::visibleTo($user)
                ->with('project:id,name')
                ->orderBy('expense_date', 'desc')
                ->get()
                ->map(fn($e) => [
                    'id' => $e->id,
                    'title' => $e->title,
                    'description' => $e->description,
                    'amount' => $e->amount,
                    'currency' => $e->currency ?? 'KES',
                    'category' => $e->category,
                    'payment_method' => $e->payment_method,
                    'recipient' => $e->recipient,
                    'reference_number' => $e->reference_number,
                    'purpose' => $e->purpose,
                    'time' => $e->time,
                    'receipt_url' => $e->receipt_url ?: null,
                    'expense_date' => $e->expense_date->format('Y-m-d'),
                    'status' => $e->status,
                    'project_id' => $e->project_id,
                    'project_name' => $e->project?->name ?? 'N/A',
                ]),
            'projects' => $this->getClientProjects()
        ]);
    }

    public function create()
    {
        return Page::render('Expenses/Create', [
            'projects' => $this->getEditableProjects(),
            'zones' => $this->getEditableZones(),
        ]);
    }

    public function store(StoreExpenseRequest $request)
    {
        $expense = Expense::create([
            ...$request->validated(),
            'user_id' => auth()->id(),
            'currency' => $request->input('currency', $request->user()->preference('currency')),
            'status' => 'paid',
        ]);

        ActivityLogger::log('expense.created', sprintf('Added expense "%s" (#%d)', $expense->title, $expense->id), $expense);

        return redirect()->back()->with('success', 'Expense added successfully');
    }

    public function batchStore(StoreBatchExpenseRequest $request)
    {
        $user = auth()->user();

        $saved = [];
        $errors = [];

        Expense::withoutSyncingToSearch(function () use ($request, $user, &$saved, &$errors) {
            DB::transaction(function () use ($request, $user, &$saved, &$errors) {
                foreach ($request->input('expenses') as $index => $row) {
                    try {
                        $expense = Expense::create([
                            'title' => $row['title'],
                            'amount' => $row['amount'],
                            'category' => $row['category'],
                            'project_id' => $row['project_id'] ?? null,
                            'expense_date' => $row['expense_date'],
                            'description' => $row['description'] ?? null,
                            'payment_method' => $row['payment_method'] ?? null,
                            'recipient' => $row['recipient'] ?? null,
                            'reference_number' => $row['reference_number'] ?? null,
                            'purpose' => $row['purpose'] ?? null,
                            'time' => $row['time'] ?? null,
                            'currency' => $row['currency'] ?? $user->preference('currency'),
                            'payment_source' => $row['payment_source'] ?? null,
                            'confidence' => $row['confidence'] ?? null,
                            'source_channel' => $row['source_channel'] ?? null,
                            'status' => $row['status'] ?? 'draft',
                            'user_id' => $user->id,
                        ]);
                        $saved[] = ['index' => $index, 'id' => $expense->id];
                    } catch (\Exception $e) {
                        $errors[] = ['index' => $index, 'error' => $e->getMessage()];
                    }
                }
            });
        });

        return response()->json([
            'saved' => $saved,
            'errors' => $errors,
            'saved_count' => count($saved),
            'error_count' => count($errors),
        ]);
    }

    public function batchDestroy(Request $request)
    {
        return $this->batchDelete($request, Expense::class, 'expense');
    }

    public function batchAssignProject(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer|exists:expenses,id',
            'project_id' => 'nullable|integer|exists:projects,id,deleted_at,NULL',
        ]);

        $projectId = $request->input('project_id');

        if ($projectId) {
            $this->authorize('update', Project::findOrFail($projectId));
        }

        // Only expenses the user may change (see ExpensePolicy).
        $ids = Expense::whereIn('id', $request->input('ids'))
            ->visibleTo($request->user())
            ->with('project')
            ->get()
            ->filter(fn ($expense) => $request->user()->can('update', $expense))
            ->modelKeys();

        // A zone is one project's: moved out of it, an expense leaves its zone.
        Expense::whereIn('id', $ids)
            ->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', '!=', $projectId))
            ->update(['zone_id' => null]);
        $updated = Expense::whereIn('id', $ids)->update(['project_id' => $projectId]);

        $projectName = $projectId ? Project::find($projectId)?->name : null;

        $verb = $updated !== 1 ? 'expenses' : 'expense';

        ActivityLogger::log(
            'expense.project_assigned',
            $projectName
                ? "Assigned {$updated} {$verb} to \"{$projectName}\""
                : "Removed project from {$updated} {$verb}",
        );

        return response()->json([
            'updated' => $updated,
            'message' => $projectName
                ? "{$updated} {$verb} assigned to {$projectName}"
                : "Project removed from {$updated} {$verb}",
        ]);
    }

    public function show(Expense $expense)
    {
        $this->authorize('view', $expense);

        return Page::render('Expenses/Show', [
            'expense' => $expense->load('project:id,name', 'receipt:id,expense_id,verification_status')
                ->append('receipt_url', 'receipt_thumb_url'),
            'can' => ['update' => auth()->user()->can('update', $expense)],
        ]);
    }

    public function uploadReceipt(UploadExpenseReceiptRequest $request, Expense $expense, ReceiptProcessingService $receipts)
    {
        $expense->clearMediaCollection('receipt');
        $expense->update(['receipt_media_id' => null]);

        $expense
            ->addMediaFromRequest('receipt')
            ->usingName($request->file('receipt')->getClientOriginalName())
            ->withCustomProperties([
                'uploaded_by' => auth()->id(),
            ])
            ->toMediaCollection('receipt');

        // List it under Receipts too, like receipts sent by chat or checked on Receipt Verification.
        $media = $expense->getFirstMedia('receipt');
        $ocr = $media
            ? $receipts->readReceipt($media->getPathRelativeToRoot(), $media->disk)
            : null;
        $receipts->recordReceipt($expense, $ocr, $request->file('receipt')->getClientOriginalName());

        return response()->json([
            'success' => true,
            'receipt_url' => $expense->getFirstMediaUrl('receipt'),
            'receipt_thumb_url' => $expense->getFirstMediaUrl('receipt', 'thumb'),
        ]);
    }

    /**
     * A photo or document already on the server becomes the receipt, without
     * a second copy: the expense points at its file. It is read like an
     * uploaded receipt.
     */
    public function useUploadedReceipt(Request $request, Expense $expense, ReceiptProcessingService $receipts, \App\Services\UploadedFiles $files)
    {
        $this->authorize('update', $expense);
        $data = $request->validate([
            'kind' => 'required|in:photo,document',
            'id' => 'required|integer',
        ]);

        $media = $files->media($request->user(), $data['kind'], (int) $data['id'], $expense->project_id);
        if (! $media || ! \App\Services\UploadedFiles::isImageOrPdf($media->mime_type)) {
            return response()->json(['message' => 'Choose a photo or a PDF or image document of this project.'], 422);
        }

        $expense->clearMediaCollection('receipt');
        $expense->update(['receipt_media_id' => $media->id]);

        $ocr = $receipts->readReceipt($media->getPathRelativeToRoot(), $media->disk);
        $receipts->recordReceipt($expense->fresh(), $ocr, $media->file_name);

        return response()->json([
            'success' => true,
            'receipt_url' => $expense->fresh()->receipt_url,
            'receipt_thumb_url' => $expense->fresh()->receipt_thumb_url,
        ]);
    }

    public function removeReceipt(Expense $expense)
    {
        $this->authorize('update', $expense);

        $expense->clearMediaCollection('receipt');
        $expense->update(['receipt_media_id' => null]);
        $expense->receipt()->first()?->delete();

        return response()->json(['success' => true]);
    }

    public function edit(Expense $expense)
    {
        $this->authorize('update', $expense);

        return Page::render('Expenses/Edit', [
            'expense' => $expense,
            'projects' => $this->getEditableProjects(),
            'zones' => $this->getEditableZones(),
        ]);
    }

    public function update(UpdateExpenseRequest $request, Expense $expense)
    {
        $expense->update($request->validated());

        ActivityLogger::log('expense.updated', sprintf('Updated expense "%s" (#%d)', $expense->title, $expense->id), $expense);

        return $this->respondOrRedirect($request, 'Expense updated successfully');
    }

    public function destroy(Request $request, Expense $expense)
    {
        $this->authorize('delete', $expense);

        DB::transaction(function () use ($expense) {
            Expense::withoutSyncingToSearch(fn () => $expense->delete());

            ActivityLogger::log('expense.deleted', sprintf('Deleted expense "%s" (#%d)', $expense->title, $expense->id), $expense);
        });

        return redirect()->back()->with('success', 'Expense deleted successfully');
    }
}

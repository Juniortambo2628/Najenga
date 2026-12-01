<?php

namespace App\Http\Controllers;

use App\Http\Requests\AnalyzeBulkReceiptRequest;
use App\Http\Requests\AnalyzeReceiptRequest;
use App\Http\Requests\FileReceiptDocumentRequest;
use App\Http\Requests\MatchReceiptRequest;
use App\Http\Requests\StoreBulkReceiptRequest;
use App\Http\Requests\StoreReceiptRequest;
use App\Http\Requests\UpdateReceiptRequest;
use App\Models\Document;
use App\Models\Expense;
use App\Services\ActivityLogger;
use App\Services\OcrService;
use App\Services\ReceiptParser;
use App\Services\ReceiptProcessingService;
use App\Services\Receipts\ReceiptReader;
use App\Traits\HasProjectScope;
use App\Notifications\ReceiptRejectedNotification;
use App\Services\Receipts\ReceiptChecks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class ReceiptController extends Controller
{
    use HasProjectScope;
    public function __construct(
        protected OcrService $ocr,
        protected ReceiptParser $parser,
        protected ReceiptProcessingService $receipts,
        protected ReceiptReader $reader,
        protected ReceiptChecks $checks,
    ) {
    }

    public function verification()
    {
        return \App\Http\Page::render('ReceiptVerification', [
            'projects' => $this->getEditableProjects(),
        ]);
    }

    public function index()
    {
        $receipts = \App\Models\Receipt::whereHas('expense', fn ($q) => $q->visibleTo(auth()->user()))
            ->with('expense:id,user_id,project_id,title,amount,expense_date,recipient,reference_number')
            ->orderBy('created_at', 'desc')
            ->get();
        $checks = $this->checks->checkMany($receipts);

        return \App\Http\Page::render('Receipts/Index', [
            'receipts' => $receipts->map(fn ($receipt) => $receipt->setAttribute('checks', [
                'problems' => $checks[$receipt->id]['problems'] ?? [],
                'duplicates' => count($checks[$receipt->id]['duplicates'] ?? []),
            ])->unsetRelation('expense')),
        ]);
    }

    public function analyze(AnalyzeReceiptRequest $request)
    {
        try {
            $uploaded = $request->file('receipt');
            $path = $uploaded->store('temp_receipts', 'local');
            $result = $this->readUpload($path, $uploaded->getClientOriginalName(), $request->integer('project_id') ?: null);

            if (!$result['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $result['message'],
                ], 500);
            }

            return response()->json($result);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('OCR Execution Failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'OCR Failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Read a photo or document already uploaded to the project, in place: no
     * copy is made. The expense sheet fills a row from it, then links that
     * file as the row's receipt.
     */
    public function analyzeUploaded(Request $request, \App\Services\UploadedFiles $files)
    {
        $data = $request->validate([
            'project_id' => 'required|integer|exists:projects,id,deleted_at,NULL',
            'kind' => 'required|in:photo,document',
            'id' => 'required|integer',
        ]);
        $this->authorize('view', \App\Models\Project::findOrFail($data['project_id']));

        $media = $files->media($request->user(), $data['kind'], (int) $data['id'], (int) $data['project_id']);
        if (! $media || ! \App\Services\UploadedFiles::isImageOrPdf($media->mime_type)) {
            return response()->json(['success' => false, 'message' => 'Choose a photo or a PDF or image document of this project.'], 422);
        }

        $ocr = $this->ocr->extractText($media->getPath());
        if (! ($ocr['success'] ?? false)) {
            return response()->json(['success' => false, 'message' => $ocr['message'] ?? 'The file couldn\'t be read.'], 422);
        }
        $text = $ocr['text'] ?? '';
        $first = $this->reader->read($text, $ocr['alternatives'] ?? [])['expenses'][0] ?? null;

        return response()->json([
            'success' => true,
            'text' => $text,
            'extracted' => $first ? [
                'title' => $first['title'],
                'amount' => $first['amount'],
                'recipient' => $first['recipient'],
                'date' => $first['date'],
                'time' => $first['time'],
                'reference_number' => $first['reference_number'],
                'payment_method' => $first['payment_method'],
            ] : null,
        ]);
    }

    /**
     * Receipt Verification's bulk read for photos and documents already in
     * the project: read in place, in the same shape as analyzeBulk, each
     * result carrying the file (media) instead of a temp_path.
     */
    public function analyzeUploadedBulk(Request $request, \App\Services\UploadedFiles $files)
    {
        $data = $request->validate([
            'project_id' => 'required|integer|exists:projects,id,deleted_at,NULL',
            'files' => 'required|array|min:1|max:20',
            'files.*.kind' => 'required|in:photo,document',
            'files.*.id' => 'required|integer',
        ]);
        $projectId = (int) $data['project_id'];
        $this->authorize('view', \App\Models\Project::findOrFail($projectId));

        $results = [];
        foreach ($data['files'] as $index => $file) {
            $media = $files->media($request->user(), $file['kind'], (int) $file['id'], $projectId);
            $name = $media?->file_name;
            if (! $media || ! \App\Services\UploadedFiles::isImageOrPdf($media->mime_type)) {
                $results[] = ['index' => $index, 'filename' => $name, 'success' => false, 'message' => 'Choose a photo or a PDF or image document of this project.'];
                continue;
            }
            try {
                $result = $this->readFrom($media->getPath(), null, ['kind' => $file['kind'], 'id' => (int) $file['id']], $name, $projectId);
                $results[] = ['index' => $index, 'filename' => $name] + $result;
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error("Reading project file #{$index} failed: " . $e->getMessage());
                $results[] = ['index' => $index, 'filename' => $name, 'success' => false, 'message' => 'OCR Failed: ' . $e->getMessage()];
            }
        }

        return response()->json(['success' => true, 'results' => $results]);
    }

    /**
     * Read one uploaded file: what it is (payments, a flight ticket, a
     * receipt, or an invoice / quotation to file as a document), and an
     * expense for each payment in it. Each expense gets its own copy of
     * the file, so saving one doesn't take the file from the others.
     *
     * @return array<string, mixed>
     */
    private function readUpload(string $path, ?string $name = null, ?int $projectId = null): array
    {
        return $this->readFrom(Storage::disk('local')->path($path), $path, null, $name, $projectId);
    }

    /**
     * Read a file: a new upload (its temp_path, copied for each payment in it)
     * or a photo or document already in the project ($media: kind and id, used
     * in place by every payment in it, with no copy).
     *
     * @param  array{kind: string, id: int}|null  $media
     * @return array<string, mixed>
     */
    private function readFrom(string $absolutePath, ?string $path, ?array $media, ?string $name = null, ?int $projectId = null): array
    {
        $ocr = $this->ocr->extractText($absolutePath);
        if (!($ocr['success'] ?? false)) {
            return ['success' => false, 'message' => $ocr['message'] ?? 'OCR Failed', 'temp_path' => $path];
        }

        $text = $ocr['text'] ?? '';
        $reading = $this->reader->read($text, $ocr['alternatives'] ?? []);

        $expenses = [];
        foreach ($reading['expenses'] as $i => $expense) {
            $tempPath = $media ? null : ($i === 0 ? $path : $this->copyUpload($path, $i));
            $mediaRef = $media ? $media + ['part' => $i] : null;
            // What the reader found, kept on the server: what the receipt says
            // stays apart from whatever is typed into the form before saving.
            Cache::put(self::readingKey($tempPath ?? self::mediaSource($mediaRef)), [
                'amount'           => $expense['amount'],
                'reference_number' => $expense['reference_number'],
                'date'             => $expense['date'],
                'recipient'        => $expense['recipient'],
                'needs_check'      => (bool) $expense['needs_check'],
                'source'           => $expense['source'],
                'confidence'       => $ocr['confidence'] ?? null,
            ], now()->addDay());
            $expenses[] = [
                'title'            => $expense['title'],
                'amount'           => $expense['amount'],
                'expense_date'     => $expense['date'],
                'time'             => $expense['time'],
                'recipient'        => $expense['recipient'],
                'payment_method'   => $expense['payment_method'],
                'reference_number' => $expense['reference_number'],
                'purpose'          => $expense['purpose'],
                'category'         => $expense['category'],
                'account'          => $expense['account'] ?? null,
                'phone'            => $expense['phone'] ?? null,
                'source'           => $expense['source'],
                'needs_check'      => $expense['needs_check'],
                'temp_path'        => $tempPath,
                'media'            => $mediaRef,
            ];
        }

        $first = $reading['expenses'][0] ?? null;

        // Flights to catch, a quotation's last day, an invoice to pay: waiting
        // on the to-do list as suggestions, and shown beside this file.
        $suggestions = app(\App\Services\Tasks\TaskSuggester::class)->suggest(
            $text,
            $reading,
            Auth::user(),
            $projectId && $this->getEditableProjects()->contains(fn (array $p) => (int) $p['id'] === $projectId) ? $projectId : null,
            null,
            $name,
        );

        return [
            'success'    => true,
            'kind'       => $reading['kind'],
            'summary'    => $reading['summary'],
            'expenses'   => $expenses,
            'document'   => $reading['document'] ? $reading['document'] + ['temp_path' => $path, 'media' => $media] : null,
            'text'       => $text,
            'confidence' => $ocr['confidence'] ?? null,
            'source'     => $ocr['source'] ?? 'unknown',
            // The first expense in the older shape, for older callers.
            'extracted'  => $first ? [
                'merchant'         => $first['title'],
                'recipient'        => $first['recipient'],
                'date'             => $first['date'],
                'time'             => $first['time'],
                'total'            => $first['amount'],
                'reference_number' => $first['reference_number'],
                'payment_method'   => $first['payment_method'],
                'purpose'          => $first['purpose'],
            ] : $this->parser->parse($text),
            'temp_path'  => $path,
            'media'      => $media,
            'suggestions' => $suggestions->map(fn ($s) => collect($s->toArray())->only(['id', 'kind', 'title', 'notes', 'due_on', 'due_time', 'as_event', 'location', 'project_id']))->values(),
        ];
    }

    private function copyUpload(string $path, int $index): string
    {
        $copy = preg_replace('/(\.[A-Za-z0-9]+)?$/', '-' . ($index + 1) . '$1', $path, 1);
        Storage::disk('local')->copy($path, $copy);

        return $copy;
    }

    /**
     * File an uploaded invoice or quotation under the project's documents:
     * it isn't an expense until it's paid (the payment is the expense).
     */
    public function fileDocument(FileReceiptDocumentRequest $request)
    {
        $projectId = (int) $request->project_id;
        if (!$this->getEditableProjects()->contains(fn (array $project) => (int) $project['id'] === $projectId)) {
            abort(403, 'You can\'t add documents to this project.');
        }

        $disk = Storage::disk('local');
        if (!$disk->exists($request->temp_path)) {
            return response()->json(['success' => false, 'message' => 'That upload is gone: upload the file again.'], 422);
        }

        $name = $request->original_name ?: basename($request->temp_path);
        $document = Document::create([
            'user_id'       => Auth::id(),
            'project_id'    => $projectId,
            'title'         => $request->title,
            'description'   => $request->description,
            'category'      => $request->category,
            'document_date' => $request->document_date,
            'original_name' => $name,
            'filename'      => $name,
            'file_path'     => '',
            'file_size'     => $disk->size($request->temp_path),
            'mime_type'     => $disk->mimeType($request->temp_path),
        ]);

        $media = $document
            ->addMediaFromDisk($request->temp_path, 'local')
            ->usingName($name)
            ->withCustomProperties(['original_name' => $name, 'source' => 'receipt_verification'])
            ->toMediaCollection('files', 'public');
        $document->update(['file_path' => \Illuminate\Support\Str::after($media->getUrl(), '/storage/')]);

        ActivityLogger::log('document.filed', sprintf('Filed %s "%s" from Receipt Verification', $request->category === 'quote' ? 'quotation' : 'invoice', $document->title), $document);

        return response()->json(['success' => true, 'document' => $document->fresh()]);
    }

    /**
     * Bulk analyze multiple receipts at once.
     * Accepts up to 20 files. Returns extracted data for each.
     */
    public function analyzeBulk(AnalyzeBulkReceiptRequest $request)
    {
        $results = [];
        $files = $request->file('receipts');

        foreach ($files as $index => $uploaded) {
            try {
                $path = $uploaded->store('temp_receipts', 'local');
                $result = $this->readUpload($path, $uploaded->getClientOriginalName(), $request->integer('project_id') ?: null);
                $results[] = ['index' => $index, 'filename' => $uploaded->getClientOriginalName()] + ($result['success'] ? $result : [
                    'success'   => false,
                    'message'   => $result['message'],
                    'temp_path' => $path,
                ]);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error("Bulk OCR Failed for file #{$index}: " . $e->getMessage());
                $results[] = [
                    'index'    => $index,
                    'filename' => $uploaded->getClientOriginalName(),
                    'success'  => false,
                    'message'  => 'OCR Failed: ' . $e->getMessage(),
                ];
            }
        }

        // Overlapping screenshots show the same payment twice: the later
        // copy is marked, so it isn't saved twice.
        $seen = [];
        foreach ($results as &$result) {
            foreach ($result['expenses'] ?? [] as $i => $expense) {
                $ref = $expense['reference_number'] ?? null;
                if (!is_string($ref) || strlen($ref) < 6) {
                    continue;
                }
                if (isset($seen[$ref])) {
                    $result['expenses'][$i]['duplicate_of'] = $seen[$ref];
                } else {
                    $seen[$ref] = $result['filename'];
                }
            }
        }
        unset($result);

        return response()->json([
            'success' => true,
            'count'   => count($results),
            'results' => $results,
        ]);
    }

    /**
     * Bulk store multiple expenses at once.
     */
    public function storeBulk(StoreBulkReceiptRequest $request)
    {
        $saved = [];
        $errors = [];

        foreach ($request->input('expenses') as $index => $expenseData) {
            try {
                $matchedExpense = $this->pickMatchingExpense(
                    $this->matchingExpenses($expenseData['reference_number'] ?? null),
                    $expenseData['expense_date'] ?? null,
                    $expenseData['time'] ?? null,
                );

                if ($matchedExpense) {
                    if (! empty($expenseData['update_matched'])) {
                        $matchedExpense->update(collect($expenseData)->only([
                            'title', 'amount', 'expense_date', 'time', 'recipient', 'payment_method',
                            'reference_number', 'purpose', 'category',
                        ])->all());
                    }
                    $source = $this->attachSource($matchedExpense, $expenseData, $expenseData['reference_number'] ?? null, $expenseData['recipient'] ?? null, $expenseData['ocr_source'] ?? 'local-tesseract');
                    $this->saveReceiptExpenseData($matchedExpense, $expenseData, ! empty($expenseData['update_matched']), $source);
                    $saved[] = ['index' => $index, 'expense' => $matchedExpense->fresh(), 'matched' => true];
                    continue;
                }

                $amount = isset($expenseData['amount']) && $expenseData['amount'] !== '' ? $expenseData['amount'] : 0;
                $expense = \App\Models\Expense::withoutSyncingToSearch(function () use ($expenseData, $index, $amount) {
                    return Expense::create([
                        'user_id'          => Auth::id(),
                        'title'            => $expenseData['title'] ?: 'Untitled',
                        'amount'           => $amount,
                        'expense_date'     => $expenseData['expense_date'] ?: now()->toDateString(),
                        'time'             => $expenseData['time'] ?? null,
                        'recipient'        => $expenseData['recipient'] ?? null,
                        'payment_method'   => $expenseData['payment_method'] ?? 'other',
                        'reference_number' => $expenseData['reference_number'] ?? null,
                        'purpose'          => $expenseData['purpose'] ?? null,
                        'category'         => $expenseData['category'] ?? 'Other',
                        'project_id'       => $expenseData['project_id'] ?? null,
                    ]);
                });

                $source = $this->attachSource($expense, $expenseData, $expenseData['reference_number'] ?? null, $expenseData['recipient'] ?? null, $expenseData['ocr_source'] ?? 'local-tesseract');
                $this->saveReceiptExpenseData($expense, $expenseData, true, $source);

                $saved[] = ['index' => $index, 'expense' => $expense->fresh(), 'matched' => false];
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error("Bulk store failed for expense #{$index}: " . $e->getMessage());
                $errors[] = ['index' => $index, 'message' => $e->getMessage()];
            }
        }

        return response()->json([
            'success' => true,
            'saved'   => $saved,
            'errors'  => $errors,
            'count'   => count($saved),
        ]);
    }

    public function store(StoreReceiptRequest $request)
    {
        $matchedExpense = $this->pickMatchingExpense(
            $this->matchingExpenses($request->reference_number),
            $request->expense_date,
            $request->time,
        );

        if ($matchedExpense) {
            $this->authorize('update', $matchedExpense);

            if ($request->boolean('update_matched')) {
                $matchedExpense->update($this->expenseDetailsFromRequest($request));
            }

            $source = $this->attachSource($matchedExpense, $request->only(['temp_path', 'media']), $request->reference_number, $request->recipient, $request->input('ocr_source', 'local-tesseract'));
            $this->saveReceiptExpenseData(
                $matchedExpense,
                $this->expenseDetailsFromRequest($request),
                $request->boolean('update_matched'),
                $source,
            );

            ActivityLogger::log('receipt.attached', sprintf('Attached a receipt to expense (#%d)', $matchedExpense->id), $matchedExpense);

            return response()->json([
                'success' => true,
                'expense' => $matchedExpense->fresh(),
                'matched' => true,
            ]);
        }

        $expense = \App\Models\Expense::withoutSyncingToSearch(fn () => $this->createExpenseFromRequest($request));

            ActivityLogger::log('receipt.created', sprintf('Created expense (#%d) from a receipt', $expense->id), $expense);

        return response()->json(['success' => true, 'expense' => $expense->fresh(), 'matched' => false]);
    }

    public function match(MatchReceiptRequest $request)
    {
        $candidates = $this->matchingExpenses($request->reference_number);

        if ($candidates->isEmpty()) {
            return response()->json(['matched' => false]);
        }

        $matched = $this->pickMatchingExpense($candidates, $request->date, $request->time)
            ?? $candidates->first();

        if (! $request->user()->can('view', $matched)) {
            return response()->json(['matched' => false]);
        }

        return response()->json([
            'matched' => true,
            'expense' => $matched->load('media'),
        ]);
    }

    /**
     * Expenses the user can change that share this reference number.
     */
    private function matchingExpenses(?string $referenceNumber): \Illuminate\Database\Eloquent\Collection
    {
        if (!$referenceNumber) {
            return new \Illuminate\Database\Eloquent\Collection();
        }

        return Expense::where('reference_number', $referenceNumber)
            ->visibleTo(Auth::user())
            ->with('project')
            ->get()
            ->filter(fn (Expense $expense) => Auth::user()->can('update', $expense))
            ->values();
    }

    /**
     * Decide which of several candidates a receipt belongs to: a single
     * candidate outright, or several disambiguated by date (then by time).
     *
     * Returns null when the candidates stay ambiguous, which is what makes
     * ReceiptController::store() create a new expense instead of guessing.
     */
    private function pickMatchingExpense(
        \Illuminate\Database\Eloquent\Collection $candidates,
        ?string $date,
        ?string $time,
    ): ?Expense {
        if ($candidates->count() === 1) {
            return $candidates->first();
        }

        if ($candidates->count() > 1 && $date) {
            $matched = $candidates->firstWhere('expense_date', $date);

            if (!$matched && $time) {
                $matched = $candidates->first(fn ($e) => $e->expense_date === $date
                    && $e->time === $time);
            }

            return $matched ?? $candidates->first();
        }

        return null;
    }

    public function show(\App\Models\Receipt $receipt)
    {
        $this->authorize('view', $receipt);

        $receipt->load(['expense.project:id,name', 'reviewer:id,first_name,last_name']);

        $review = null;
        if (request()->boolean('review')) {
            $waiting = $this->waitingForReview();
            $review = [
                'remaining' => $waiting->count(),
                'position' => $waiting->search($receipt->id) === false ? null : $waiting->search($receipt->id) + 1,
            ];
        }

        return \App\Http\Page::render('Receipts/Show', [
            'receipt' => $receipt,
            'fileUrl' => $receipt->expense?->receipt_url ?: null,
            'checks' => $this->checks->check($receipt),
            'review' => $review,
        ]);
    }

    public function edit(\App\Models\Receipt $receipt)
    {
        $this->authorize('view', $receipt);

        return \App\Http\Page::render('Receipts/Edit', [
            'receipt' => $receipt->load('expense'),
        ]);
    }

    public function update(UpdateReceiptRequest $request, \App\Models\Receipt $receipt)
    {
        $this->authorize('update', $receipt);

        $attributes = collect($request->validated())->except(['update_matched', 'next', 'rejection_reason'])->all();
        $status = $attributes['verification_status'];
        $attributes['needs_verification'] = $status === 'pending' ? ($attributes['needs_verification'] ?? $receipt->needs_verification) : false;
        $attributes['rejection_reason'] = $status === 'rejected' ? trim((string) $request->input('rejection_reason')) : null;
        $attributes['reviewed_by'] = $status === 'pending' ? null : Auth::id();
        $attributes['reviewed_at'] = $status === 'pending' ? null : now();
        $wasRejected = $receipt->verification_status === 'rejected';
        $receipt->update($attributes);

        if ($receipt->verification_status === 'verified') {
            $this->applyReceiptDetailsToExpense($receipt);
        }

        if ($status === 'rejected' && ! $wasRejected) {
            $uploader = $receipt->expense?->user;
            if ($uploader && $uploader->id !== Auth::id()) {
                $uploader->notify(new ReceiptRejectedNotification($receipt, Auth::user()));
            }
            ActivityLogger::log('receipt.rejected', sprintf('Rejected receipt %s: %s', $receipt->original_name, $receipt->rejection_reason), $receipt);
        } elseif ($status === 'verified') {
            ActivityLogger::log('receipt.verified', sprintf('Verified receipt %s', $receipt->original_name), $receipt);
        }

        // From the review queue: straight on to the next receipt waiting.
        if ($request->boolean('next')) {
            return redirect()->route('receipts.review', ['after' => $receipt->id])->with('success', $status === 'rejected' ? 'Receipt rejected' : 'Receipt verified');
        }

        return redirect()->back()->with('success', 'Receipt updated successfully');
    }

    /**
     * The review queue: the next receipt waiting for a check that this person
     * may check, oldest first, starting after the one just done.
     */
    public function review(Request $request)
    {
        $after = (int) $request->query('after', 0);
        $waiting = $this->waitingForReview();
        $next = $waiting->first(fn (int $id) => $id > $after)
            ?? $waiting->first(fn (int $id) => $id < $after);

        if (! $next) {
            return redirect()->route('receipts.index')->with('success', 'All caught up: no receipts are waiting for a check.');
        }

        return redirect()->route('receipts.show', ['receipt' => $next, 'review' => 1]);
    }

    /**
     * Ids of the receipts waiting for a check that the signed-in person may
     * check, oldest first.
     *
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function waitingForReview(): \Illuminate\Support\Collection
    {
        $user = Auth::user();

        return \App\Models\Receipt::query()
            ->where('verification_status', 'pending')
            ->whereHas('expense', fn ($q) => $q->visibleTo($user))
            ->with('expense')
            ->orderBy('id')
            ->get()
            ->filter(fn ($receipt) => $user->can('update', $receipt))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values();
    }

    /** Read the receipt again, with the current parser (and OCR, if it was never read). */
    public function readAgain(\App\Models\Receipt $receipt)
    {
        $this->authorize('update', $receipt);

        return $this->receipts->readAgain($receipt)
            ? redirect()->back()->with('success', 'Receipt read again')
            : redirect()->back()->with('error', "Couldn't read this receipt");
    }

    public function destroy(\App\Models\Receipt $receipt)
    {
        $this->authorize('delete', $receipt);

        $receipt->delete();

        ActivityLogger::log('receipt.deleted', sprintf('Deleted receipt %s', $receipt->original_name));

        return redirect()->back()->with('success', 'Receipt deleted successfully');
    }

    /**
     * Create an expense from validated receipt data and attach the receipt media.
     */
    private function createExpenseFromRequest(StoreReceiptRequest $request): Expense
    {
        $expense = Expense::create([
            'user_id'          => Auth::id(),
            ...$this->expenseDetailsFromRequest($request),
            'project_id'       => $request->project_id,
        ]);

        $source = $this->attachSource($expense, $request->only(['temp_path', 'media']), $request->reference_number, $request->recipient, $request->input('ocr_source', 'local-tesseract'));
        $this->saveReceiptExpenseData($expense, $this->expenseDetailsFromRequest($request), true, $source);

        return $expense;
    }

    private function expenseDetailsFromRequest(StoreReceiptRequest $request): array
    {
        return [
            'title' => $request->title ?: 'Untitled',
            'amount' => $request->amount ?? 0,
            'expense_date' => $request->expense_date ?: now()->toDateString(),
            'time' => $request->time,
            'recipient' => $request->recipient,
            'payment_method' => $request->payment_method ?? 'other',
            'reference_number' => $request->reference_number,
            'purpose' => $request->purpose,
            'category' => $request->category ?? 'Other',
        ];
    }

    private function applyReceiptDetailsToExpense(\App\Models\Receipt $receipt): void
    {
        $details = $receipt->ocr_data ?? [];
        $expense = $receipt->expense;
        if (! $expense || ! is_array($details) || ($details['_sync_to_expense_on_verify'] ?? true) === false) {
            return;
        }

        $expense->update(array_filter([
            'title' => $details['merchant'] ?? $details['recipient'] ?? null,
            'amount' => $details['total'] ?? null,
            'expense_date' => $details['date'] ?? null,
            'time' => $details['time'] ?? null,
            'recipient' => $details['recipient'] ?? null,
            'payment_method' => $details['payment_method'] ?? null,
            'reference_number' => $details['reference_number'] ?? null,
        ], fn ($value) => $value !== null && $value !== ''));
    }

    /**
     * Preserve corrected values and the user's consent for later verification.
     * The reader's own values (kept when the file was read) go in
     * ocr_data._reading and the extracted columns, so the receipt can be
     * checked against its expense; then it verifies itself if they agree.
     */
    private function saveReceiptExpenseData(Expense $expense, array $data, bool $syncOnVerify, ?string $source = null): void
    {
        $receipt = $expense->receipt()->first();
        if (! $receipt) {
            return;
        }

        $reading = $source ? Cache::pull(self::readingKey($source)) : null;
        $ocrData = is_array($receipt->ocr_data) ? $receipt->ocr_data : [];
        $saved = [
            'merchant' => $data['title'] ?? null,
            'recipient' => $data['recipient'] ?? null,
            'total' => $data['amount'] ?? null,
            'date' => $data['expense_date'] ?? null,
            'time' => $data['time'] ?? null,
            'payment_method' => $data['payment_method'] ?? null,
            'reference_number' => $data['reference_number'] ?? null,
            'purpose' => $data['purpose'] ?? null,
            '_sync_to_expense_on_verify' => $syncOnVerify,
        ];

        if (is_array($reading)) {
            $reading['edited'] = (($reading['amount'] ?? null) !== null && abs((float) $reading['amount'] - (float) ($data['amount'] ?? 0)) >= 0.01)
                || strtoupper(trim((string) ($reading['reference_number'] ?? ''))) !== strtoupper(trim((string) ($data['reference_number'] ?? '')))
                || (($reading['date'] ?? null) && ($reading['date'] ?? null) !== ($data['expense_date'] ?? null));
            $saved['_reading'] = $reading;
        }

        $receipt->update([
            'ocr_data' => array_merge($ocrData, $saved),
            'extracted_amount' => is_array($reading) ? $reading['amount'] : ($data['amount'] ?? null),
            'extracted_date' => is_array($reading) ? $reading['date'] : ($data['expense_date'] ?? null),
            'extracted_merchant' => is_array($reading) ? ($reading['recipient'] ?? $data['title'] ?? null) : ($data['title'] ?? $data['recipient'] ?? null),
            'extracted_receipt_id' => is_array($reading) ? $reading['reference_number'] : ($data['reference_number'] ?? null),
            'ocr_confidence' => $receipt->ocr_confidence ?? (is_array($reading) ? $this->asFraction($reading['confidence'] ?? null) : null),
        ]);

        $this->checks->autoVerify($receipt->fresh(['expense']));
    }

    private function asFraction(mixed $confidence): ?float
    {
        if ($confidence === null || $confidence === '') {
            return null;
        }
        $value = (float) $confidence;

        return $value > 1 ? $value / 100 : $value;
    }

    /** The key a project file's reading is kept under: one per payment in it. */
    private static function mediaSource(array $media): string
    {
        return 'media:' . $media['kind'] . ':' . (int) $media['id'] . ':' . (int) ($media['part'] ?? 0);
    }

    /**
     * Attach what a receipt was read from: a new upload (temp_path) is moved
     * into the expense; a photo or document already in the project (media)
     * becomes its receipt in place, with no copy. Returns the key its reading
     * is kept under.
     */
    private function attachSource(Expense $expense, array $data, ?string $referenceNumber, ?string $recipient, string $ocrSource): string
    {
        if (! empty($data['media'])) {
            $media = app(\App\Services\UploadedFiles::class)->media(Auth::user(), $data['media']['kind'], (int) $data['media']['id'], $expense->project_id);
            if (! $media || ! \App\Services\UploadedFiles::isImageOrPdf($media->mime_type)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['project_id' => 'That file is in another project: keep the project it was chosen from.']);
            }
            $expense->clearMediaCollection('receipt');
            $expense->update(['receipt_media_id' => $media->id]);
            $this->receipts->recordReceipt($expense->fresh(), $this->receipts->readReceipt($media->getPathRelativeToRoot(), $media->disk), $media->file_name);

            return self::mediaSource($data['media']);
        }

        $this->receipts->attachReceiptMedia($expense, $data['temp_path'], $referenceNumber, $recipient, $ocrSource, $this->receipts->readReceipt($data['temp_path']));

        return $data['temp_path'];
    }

    private static function readingKey(string $tempPath): string
    {
        return 'receipt-reading:' . Auth::id() . ':' . sha1($tempPath);
    }
}

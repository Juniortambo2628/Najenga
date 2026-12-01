<?php

namespace App\Http\Controllers;

use App\Http\Requests\MoveDocumentRequest;
use App\Http\Requests\StoreDocumentRequest;
use App\Http\Requests\UpdateDocumentRequest;
use App\Models\Document;
use App\Models\Folder;
use App\Models\Project;
use App\Traits\HasProjectScope;
use App\Traits\AttachesMediaFromRequest;
use App\Traits\BatchDeletes;
use App\Traits\BatchDownloads;
use App\Traits\RespondsWithModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Page;

class DocumentController extends Controller
{
    use HasProjectScope, AttachesMediaFromRequest, BatchDeletes, BatchDownloads, RespondsWithModel;
    public function index()
    {
        $user = auth()->user();
        return Page::render('Documents', [
            'documents' => Document::visibleTo($user)
                ->with('project:id,name')
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(fn ($d) => [
                    'id' => $d->id,
                    'title' => $d->title,
                    'document_type' => $d->category ?? 'other',
                    'mime_type' => $d->mime_type,
                    'project_id' => $d->project_id,
                    'project_name' => $d->project?->name ?? 'N/A',
                    'document_date' => $d->created_at->format('M d, Y'),
                    'file_path' => $d->file_path,
                    'thumb_url' => $d->thumb_url,
                    'preview_url' => $d->getFirstMediaUrl('files'),
                    'original_name' => $d->original_name ?? $d->filename,
                    'folder_id' => $d->folder_id,
                ]),
            'folders' => \App\Models\Folder::whereIn('project_id',
                    Project::accessibleBy($user)->pluck('id')
                )
                ->with('children')
                ->get()
                ->map(fn ($f) => [
                    'id' => $f->id,
                    'name' => $f->name,
                    'parent_id' => $f->parent_id,
                    'project_id' => $f->project_id,
                ]),
            'projects' => $this->getClientProjects(),
        ]);
    }

    public function create()
    {
        return Page::render('Documents/Create', [
            'projects' => $this->getEditableProjects(),
            'zones' => $this->getEditableZones(),
        ]);
    }

    public function store(StoreDocumentRequest $request)
    {
        $projectId = $request->project_id ?? Project::where('client_id', $request->user()->id)->value('id');

        if (!$projectId) {
            return $this->respondErrorOrRedirect($request, 'Please create a project first before uploading documents.');
        }

        $uploadedDocuments = [];
        $errors = [];
        $skipped = [];

        if ($request->hasFile('documents')) {
            foreach ($request->file('documents') as $index => $file) {
                // The same file is already in this project: keep the one copy.
                $hash = hash_file('sha256', $file->getRealPath());
                $existing = Document::where('project_id', $projectId)->where('content_hash', $hash)->first();
                if ($existing) {
                    $skipped[] = $file->getClientOriginalName();
                    // Uploading it again still asks for its to-dos: it may have been
                    // read before the reader knew its layout (a suggestion isn't made twice).
                    if (\App\Jobs\DetectTasksInDocument::readable($existing->mime_type, $existing->original_name)) {
                        \App\Jobs\DetectTasksInDocument::dispatch($existing);
                    }

                    continue;
                }

                try {
                    $document = Document::create([
                        'content_hash' => $hash,
                        'user_id' => $request->user()->id,
                        'project_id' => $projectId,
                        'folder_id' => $request->folder_id ?: null,
                        'zone_id' => $request->zone_id ?: null,
                        'title' => pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
                        'original_name' => $file->getClientOriginalName(),
                        'file_path' => '',
                        'filename' => $file->getClientOriginalName(),
                        'file_size' => $file->getSize(),
                        'mime_type' => $file->getMimeType(),
                    ]);

                    $this->attachUploadedFile($document, $file, 'files');

                    if ($media = $document->getFirstMedia('files')) {
                        $relativePath = \Illuminate\Support\Str::after($media->getUrl(), '/storage/');
                        $document->update(['file_path' => $relativePath]);
                    }

                    if (\App\Jobs\DetectTasksInDocument::readable($document->mime_type, $document->original_name)) {
                        \App\Jobs\DetectTasksInDocument::dispatch($document);
                    }

                    $uploadedDocuments[] = $document->fresh();
                } catch (\Exception $e) {
                    $errors[] = ['index' => $index, 'file' => $file->getClientOriginalName(), 'error' => $e->getMessage()];
                }
            }
        }

        if (empty($uploadedDocuments) && empty($errors) && !empty($skipped)) {
            $message = count($skipped) === 1
                ? sprintf('"%s" is already in this project\'s documents: nothing new to upload.', $skipped[0])
                : sprintf('These %d files are already in this project\'s documents: nothing new to upload.', count($skipped));

            return $this->respondOrRedirect($request, $message, response()->json(['message' => $message, 'documents' => [], 'skipped' => $skipped]));
        }

        if (empty($uploadedDocuments) && !empty($errors)) {
            $message = 'Upload failed';

            return $this->respondErrorOrRedirect($request, $message, response()->json(
                ['message' => $message, 'errors' => $errors],
                500,
            ));
        }

        $message = 'Documents uploaded successfully'.($skipped ? sprintf(' (%d already here, not uploaded again)', count($skipped)) : '');

        return $this->respondOrRedirect($request, $message, response()->json([
            'message' => $message,
            'documents' => $uploadedDocuments,
            'skipped' => $skipped ?: null,
            'errors' => $errors ?: null,
        ]));
    }

    public function show(Document $document)
    {
        $this->authorize('view', $document);

        return Page::render('Documents/Show', [
            'document' => $document->load('project:id,name', 'folder:id,name')
                ->append('file_url', 'thumb_url'),
            'can' => ['update' => auth()->user()->can('update', $document)],
        ]);
    }

    public function edit(Document $document)
    {
        $this->authorize('update', $document);

        return Page::render('Documents/Edit', [
            'document' => $document,
            'projects' => $this->getEditableProjects(),
            'zones' => $this->getEditableZones(),
            'folders' => \App\Models\Folder::whereIn('project_id',
                Project::accessibleBy(auth()->user())->pluck('id')
            )->get(['id', 'name', 'parent_id', 'project_id']),
        ]);
    }

    public function update(UpdateDocumentRequest $request, Document $document)
    {
        $document->update($request->validated());

        return $this->respondOrRedirect($request, 'Document updated successfully');
    }

    public function destroy(Request $request, Document $document)
    {
        $this->authorize('delete', $document);

        DB::transaction(fn () => Document::withoutSyncingToSearch(fn () => $document->delete()));

        return $this->respondOrRedirect($request, 'Document deleted successfully');
    }

    public function batchDestroy(Request $request)
    {
        return $this->batchDelete($request, Document::class, 'document');
    }

    public function download(Request $request)
    {
        return $this->batchDownload($request, Document::class, 'document');
    }

    public function move(MoveDocumentRequest $request, Document $document)
    {
        $validated = $request->validated();

        $document->update(['folder_id' => $validated['folder_id'] ?? null]);

        return redirect()->back()->with('success', 'Document moved successfully');
    }
}

<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Photo;
use App\Models\User;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The PDFs and images already on the server for a project (its documents and
 * photos), so a form that needs one can use it instead of a second upload:
 * a receipt, a floor plan.
 */
class UploadedFiles
{
    public static function isImageOrPdf(?string $mime): bool
    {
        return $mime === 'application/pdf' || str_starts_with((string) $mime, 'image/');
    }

    /**
     * The project's documents (PDFs and images) and photos the person can see, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function list(User $user, int $projectId, int $limit = 200): array
    {
        $documents = Document::visibleTo($user)->where('project_id', $projectId)->latest()->take($limit)->get()
            ->filter(fn (Document $d) => self::isImageOrPdf($d->mime_type) && $d->getFirstMedia('files'))
            ->map(fn (Document $d) => [
                'kind' => 'document',
                'id' => $d->id,
                'title' => $d->title ?: $d->original_name,
                'mime_type' => $d->mime_type,
                'category' => $d->category,
                'url' => $d->getFirstMediaUrl('files'),
                'thumb_url' => str_starts_with((string) $d->mime_type, 'image/') ? $d->getFirstMediaUrl('files') : null,
                'date' => ($d->document_date ?? $d->created_at)?->format('Y-m-d'),
            ]);

        $photos = Photo::visibleTo($user)->where('project_id', $projectId)->latest('photo_date')->latest('id')->take($limit)->get()
            ->filter(fn (Photo $p) => (bool) $p->getFirstMedia('photos'))
            ->map(fn (Photo $p) => [
                'kind' => 'photo',
                'id' => $p->id,
                'title' => $p->title ?: $p->original_name,
                'mime_type' => $p->mime_type ?: 'image/jpeg',
                'category' => 'photo',
                'url' => $p->preview_url ?: $p->photo_url,
                'thumb_url' => $p->thumb_url,
                'date' => ($p->photo_date ?? $p->created_at)?->format('Y-m-d'),
            ]);

        return $documents->concat($photos)->sortByDesc('date')->values()->take($limit)->all();
    }

    /** The file of one of the project's documents or photos, if the person can see it. */
    public function media(User $user, string $kind, int $id, ?int $projectId): ?Media
    {
        $record = match ($kind) {
            'document' => Document::visibleTo($user)->where('project_id', $projectId)->find($id),
            'photo' => Photo::visibleTo($user)->where('project_id', $projectId)->find($id),
            default => null,
        };

        return $record?->getFirstMedia($kind === 'document' ? 'files' : 'photos');
    }
}

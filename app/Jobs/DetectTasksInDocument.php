<?php

namespace App\Jobs;

use App\Models\Document;
use App\Services\Documents\DocumentText;
use App\Services\Receipts\ReceiptReader;
use App\Services\Tasks\TaskSuggester;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Reads a document that was just uploaded (a ticket, a quotation, a letter
 * from the engineer, a programme of works in Word or Excel) and suggests the
 * to-dos and meetings in it to the person who uploaded it and the project's
 * editors.
 */
class DetectTasksInDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(public Document $document)
    {
    }

    /** A file this can read: PDF, image, Word, Excel, text or CSV. */
    public static function readable(?string $mime, ?string $name = null): bool
    {
        return DocumentText::readable($mime, $name);
    }

    public function handle(DocumentText $reader, ReceiptReader $receipts, TaskSuggester $suggester): void
    {
        $document = $this->document;
        $media = $document->getFirstMedia('files');
        $uploader = $document->user;
        if (! $media || ! $uploader || ! self::readable($media->mime_type, $document->original_name ?: $media->file_name) || ! is_file($media->getPath())) {
            return;
        }

        try {
            $read = $reader->read($media->getPath(), $media->mime_type, $document->original_name ?: $media->file_name);
        } catch (\Throwable $e) {
            Log::warning('Reading a document for to-dos failed: ' . $e->getMessage(), ['document' => $document->id]);

            return;
        }
        if (! $read || trim($read['text']) === '') {
            return;
        }

        $suggester->suggest($read['text'], $receipts->read($read['text'], $read['alternatives']), $uploader, $document->project_id, $document, $document->title);
    }
}

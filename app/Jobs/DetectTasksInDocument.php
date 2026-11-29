<?php

namespace App\Jobs;

use App\Models\Document;
use App\Services\OcrService;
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
 * from the engineer) and suggests the to-dos and meetings in it to the
 * person who uploaded it and the project's editors.
 */
class DetectTasksInDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(public Document $document)
    {
    }

    /** A PDF or an image, by its type or (when the type was guessed wrong) its name. */
    public static function readable(?string $mime, ?string $name = null): bool
    {
        return $mime === 'application/pdf'
            || str_starts_with((string) $mime, 'image/')
            || (bool) preg_match('/\.(pdf|jpe?g|png|webp|heic)$/i', (string) $name);
    }

    public function handle(OcrService $ocr, ReceiptReader $reader, TaskSuggester $suggester): void
    {
        $document = $this->document;
        $media = $document->getFirstMedia('files');
        $uploader = $document->user;
        if (! $media || ! $uploader || ! self::readable($media->mime_type, $media->file_name) || ! is_file($media->getPath())) {
            return;
        }

        try {
            $result = $ocr->extractText($media->getPath());
        } catch (\Throwable $e) {
            Log::warning('Reading a document for to-dos failed: ' . $e->getMessage(), ['document' => $document->id]);

            return;
        }
        if (! ($result['success'] ?? false) || trim((string) ($result['text'] ?? '')) === '') {
            return;
        }

        $text = $result['text'];
        $suggester->suggest($text, $reader->read($text, $result['alternatives'] ?? []), $uploader, $document->project_id, $document, $document->title);
    }
}

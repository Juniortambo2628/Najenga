<?php

namespace App\Console\Commands;

use App\Jobs\DetectTasksInDocument;
use App\Models\Document;
use App\Models\Receipt;
use App\Services\OcrService;
use App\Services\ReceiptProcessingService;
use Illuminate\Console\Command;

/**
 * Reads recent uploads for to-dos again: documents, and receipts (a flight
 * ticket kept as an expense's receipt is a receipt, not a document). After
 * the reader learns a new layout (a ticket it missed), files already
 * uploaded get their suggestions too. A suggestion already made isn't made
 * twice, nor one that was dismissed.
 */
class ScanDocumentsForTasks extends Command
{
    protected $signature = 'tasks:scan-documents {--days=14 : Uploads in this many days} {--dry : List them, read nothing}';

    protected $description = 'Read recent documents and receipts for to-dos and flights again';

    public function handle(OcrService $ocr, ReceiptProcessingService $receipts): int
    {
        $since = now()->subDays(max(1, (int) $this->option('days')));
        $dry = (bool) $this->option('dry');

        $documents = Document::where('created_at', '>=', $since)->get()
            ->filter(fn (Document $d) => DetectTasksInDocument::readable($d->mime_type, $d->original_name));
        foreach ($documents as $document) {
            $this->line("document {$document->id}  {$document->title}");
            if (! $dry) {
                DetectTasksInDocument::dispatchSync($document);
            }
        }

        $read = Receipt::with('expense')->where('created_at', '>=', $since)->get()->filter(fn (Receipt $r) => $r->expense);
        foreach ($read as $receipt) {
            $expense = $receipt->expense;
            $this->line("receipt  {$receipt->id}  {$expense->title}  ({$receipt->original_name})");
            if ($dry) {
                continue;
            }
            // The text read when it was uploaded; else read the file again.
            $text = (string) $receipt->extracted_text;
            if (trim($text) === '' && ($media = $expense->receiptMedia()) && is_file($media->getPath())) {
                $text = (string) ($ocr->extractText($media->getPath())['text'] ?? '');
            }
            $waiting = $receipts->suggestTasks($expense, $text, (string) $receipt->original_name);
            $this->line('         ' . ($waiting ? "{$waiting} to-do" . ($waiting === 1 ? '' : 's') . ' waiting in Suggested' : 'no to-dos found'));
        }

        $this->info(sprintf('%s %d document%s and %d receipt%s.', $dry ? 'Would read' : 'Read', $documents->count(), $documents->count() === 1 ? '' : 's', $read->count(), $read->count() === 1 ? '' : 's'));

        return self::SUCCESS;
    }
}

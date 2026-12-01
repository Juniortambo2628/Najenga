<?php

namespace App\Console\Commands;

use App\Jobs\DetectTasksInDocument;
use App\Models\Document;
use Illuminate\Console\Command;

/**
 * Reads recent documents for to-dos again: after the reader learns a new
 * layout (a ticket it missed), the files already uploaded get their
 * suggestions too. A suggestion already made isn't made twice.
 */
class ScanDocumentsForTasks extends Command
{
    protected $signature = 'tasks:scan-documents {--days=14 : Documents uploaded in this many days} {--dry : List them, read nothing}';

    protected $description = 'Read recent documents for to-dos and flights again';

    public function handle(): int
    {
        $documents = Document::where('created_at', '>=', now()->subDays(max(1, (int) $this->option('days'))))
            ->get()
            ->filter(fn (Document $d) => DetectTasksInDocument::readable($d->mime_type, $d->original_name));

        foreach ($documents as $document) {
            $this->line("{$document->id}  {$document->title}");
            if (! $this->option('dry')) {
                DetectTasksInDocument::dispatchSync($document);
            }
        }

        $this->info(($this->option('dry') ? 'Would read ' : 'Read ') . $documents->count() . ' document' . ($documents->count() === 1 ? '' : 's') . '.');

        return self::SUCCESS;
    }
}

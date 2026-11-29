<?php

namespace App\Jobs;

use App\Models\MilestoneCheckpoint;
use App\Services\Checkpoints\CheckpointPhotoChecker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** Claude checks a checkpoint's photo; the result is kept on the checkpoint. */
class CheckCheckpointPhoto implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public MilestoneCheckpoint $checkpoint)
    {
    }

    public function handle(CheckpointPhotoChecker $checker): void
    {
        $checkpoint = $this->checkpoint;
        $media = $checkpoint->photo?->getFirstMedia('photos');

        try {
            if (! $media) {
                throw new \RuntimeException('The checkpoint has no photo to check.');
            }
            // The 1200 px preview: enough to see, and within what Claude takes.
            $path = $media->hasGeneratedConversion('preview') ? $media->getPath('preview') : $media->getPath();
            $mime = mime_content_type($path) ?: $media->mime_type;
            $result = $checker->check($checkpoint, file_get_contents($path), $mime);
        } catch (Throwable $e) {
            $checkpoint->update(['photo_check_status' => 'failed', 'photo_check_note' => $e->getMessage(), 'photo_check_verdict' => null]);

            return;
        }

        $checkpoint->update([
            'photo_check_status' => 'checked',
            'photo_check_verdict' => $result['verdict'],
            'photo_check_note' => $result['note'],
            'photo_checked_at' => now(),
        ]);
    }
}

<?php

namespace App\Jobs;

use App\Models\GoogleCalendarAccount;
use App\Models\GoogleTaskLink;
use App\Models\Task;
use App\Services\Calendar\GoogleAccessRevoked;
use App\Services\Calendar\GoogleCalendar;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Brings one person's Google copy of a to-do in line: there while it's open,
 * has a day and is theirs; gone once it's ticked off, deleted, undated or
 * given to someone else.
 */
class SyncTaskToGoogle implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $userId, public ?int $taskId, public ?string $googleId = null)
    {
    }

    /**
     * After a to-do changes: into its owner's calendar, and out of whoever
     * had it before.
     */
    public static function forTask(Task $task, ?int $previousOwnerId = null): void
    {
        $owner = $task->calendarOwnerId();
        if ($previousOwnerId && $previousOwnerId !== $owner) {
            static::removeFor($task->id, $previousOwnerId);
        }
        if ($owner && GoogleCalendarAccount::where('user_id', $owner)->exists()) {
            static::dispatch($owner, $task->id);
        }
    }

    /** Before a to-do is deleted: out of every calendar it's in. */
    public static function removeAll(Task $task): void
    {
        GoogleTaskLink::where('task_id', $task->id)->pluck('user_id')->each(fn ($userId) => static::removeFor($task->id, $userId));
    }

    private static function removeFor(int $taskId, int $userId): void
    {
        $link = GoogleTaskLink::where('task_id', $taskId)->where('user_id', $userId)->first();
        if ($link) {
            static::dispatch($userId, null, $link->google_event_id);
            $link->delete();
        }
    }

    public function handle(GoogleCalendar $google): void
    {
        $account = GoogleCalendarAccount::where('user_id', $this->userId)->first();
        if (! $account) {
            return;
        }

        try {
            $task = $this->taskId ? Task::with('project')->find($this->taskId) : null;
            $link = $this->taskId ? GoogleTaskLink::where('task_id', $this->taskId)->where('user_id', $this->userId)->first() : null;
            $belongs = $task && $task->onCalendar() && $task->calendarOwnerId() === $this->userId;

            if (! $belongs) {
                if ($googleId = $this->googleId ?? $link?->google_event_id) {
                    $google->delete($account, $googleId);
                }
                $link?->delete();

                return;
            }

            $copy = $google->upsertTask($account, $task, $link?->google_event_id);
            GoogleTaskLink::updateOrCreate(
                ['task_id' => $task->id, 'user_id' => $this->userId],
                ['google_event_id' => $copy['id'], 'etag' => $copy['etag']],
            );
            $account->update(['error' => null]);
        } catch (GoogleAccessRevoked $e) {
            $account->update(['error' => $e->getMessage()]);
        }
    }
}

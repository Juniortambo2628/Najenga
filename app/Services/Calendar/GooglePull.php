<?php

namespace App\Services\Calendar;

use App\Jobs\SyncEventToGoogle;
use App\Models\CalendarEvent;
use App\Models\GoogleCalendarAccount;
use App\Models\GoogleEventLink;
use App\Models\GoogleTaskLink;
use App\Models\Task;
use App\Jobs\SyncTaskToGoogle;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * What someone changed in their Google "Najenga" calendar, brought back:
 *
 *   - moved or renamed a Najenga event they may change → changed in Najenga,
 *     and everyone invited is told;
 *   - changed one they may not → their copy is put back as it was;
 *   - deleted one → cancelled, if they may change it; else they declined;
 *   - added one there themselves → a personal event in Najenga.
 */
class GooglePull
{
    public function __construct(protected GoogleCalendar $google, protected EventInvites $invites)
    {
    }

    /** @return int how many changes were brought back */
    public function pull(GoogleCalendarAccount $account): int
    {
        try {
            $changes = $this->google->changes($account);
            if ($changes === null) {
                // Google forgot where we were: read everything again.
                $account->update(['sync_token' => null]);
                $changes = $this->google->changes($account->fresh());
            }
        } catch (GoogleAccessRevoked $e) {
            $account->update(['error' => $e->getMessage()]);

            return 0;
        }

        $user = $account->user;
        $applied = 0;
        foreach ($changes['items'] ?? [] as $item) {
            $applied += $this->apply($user, $item) ? 1 : 0;
        }

        $account->update(['sync_token' => $changes['sync_token'] ?? null, 'last_synced_at' => now(), 'error' => null]);

        return $applied;
    }

    private function apply(User $user, array $item): bool
    {
        $googleId = $item['id'] ?? null;
        if (! $googleId) {
            return false;
        }
        // A to-do's copy: handled apart, never mistaken for an event added there.
        $taskId = $item['extendedProperties']['private']['najenga_task_id'] ?? null;
        $taskLink = GoogleTaskLink::where('user_id', $user->id)->where('google_event_id', $googleId)->first();
        if ($taskLink || $taskId) {
            return $this->applyTask($user, $item, $taskLink, $taskId ? (int) $taskId : null);
        }

        $link = GoogleEventLink::where('user_id', $user->id)->where('google_event_id', $googleId)->first();

        // Our own write coming back.
        if ($link && $link->etag && $link->etag === ($item['etag'] ?? null)) {
            return false;
        }

        $najengaId = $item['extendedProperties']['private']['najenga_event_id'] ?? null;
        $event = $link ? CalendarEvent::find($link->event_id) : ($najengaId ? CalendarEvent::find((int) $najengaId) : null);
        $cancelled = ($item['status'] ?? null) === 'cancelled';

        if (! $event) {
            if ($najengaId || $cancelled) {
                return false; // gone from Najenga; nothing to bring back
            }

            return $this->createPersonal($user, $item);
        }

        $mayChange = $user->can('update', $event);

        if ($cancelled) {
            if ($mayChange) {
                $this->invites->cancelled($event, $user);
                $event->delete();
            } else {
                $event->attendees()->updateExistingPivot($user->id, ['response' => 'declined', 'responded_at' => now()]);
                $link?->delete();
            }

            return true;
        }

        if (! $mayChange) {
            SyncEventToGoogle::dispatch($user->id, $event->id);

            return false;
        }

        $times = $this->times($item);
        if (! $times['starts_at']) {
            return false;
        }
        $before = [$event->starts_at->toIso8601String(), $event->ends_at?->toIso8601String(), $event->all_day, $event->location];
        $event->update([
            'title' => mb_substr($item['summary'] ?? $event->title, 0, 191),
            'location' => isset($item['location']) ? mb_substr($item['location'], 0, 191) : null,
            ...$times,
        ]);
        $moved = $before !== [$event->starts_at->toIso8601String(), $event->ends_at?->toIso8601String(), $event->all_day, $event->location];

        GoogleEventLink::updateOrCreate(['event_id' => $event->id, 'user_id' => $user->id], ['google_event_id' => $googleId, 'etag' => $item['etag'] ?? null]);
        $this->invites->changed($event->fresh(), $user, [], $moved);

        return true;
    }

    /**
     * A to-do's copy changed in Google: deleted there means done (when they
     * may tick it off); moved or renamed changes it (when they may edit it);
     * anything else is put back at the next push.
     */
    private function applyTask(User $user, array $item, ?GoogleTaskLink $link, ?int $taskId): bool
    {
        if ($link && $link->etag && $link->etag === ($item['etag'] ?? null)) {
            return false;
        }
        $task = Task::with('project')->find($link?->task_id ?? $taskId);
        if (! $task) {
            return false;
        }

        if (($item['status'] ?? null) === 'cancelled') {
            $link?->delete();
            if ($task->isDone() || ! $user->can('complete', $task)) {
                return false;
            }
            $task->update(['status' => 'done', 'completed_at' => now(), 'completed_by' => $user->id]);
            \App\Services\ActivityLogger::log('task.completed', sprintf('Ticked off "%s" (deleted in Google Calendar)', $task->title), $task);

            return true;
        }

        if (! $user->can('update', $task)) {
            SyncTaskToGoogle::dispatch($user->id, $task->id);

            return false;
        }

        $tz = config('app.display_timezone');
        if (isset($item['start']['date'])) {
            $due = ['due_on' => $item['start']['date'], 'due_time' => null];
        } elseif (isset($item['start']['dateTime'])) {
            $start = CarbonImmutable::parse($item['start']['dateTime'])->setTimezone($tz);
            $due = ['due_on' => $start->toDateString(), 'due_time' => $start->format('H:i')];
        } else {
            return false;
        }
        $title = trim(preg_replace('/^To-do:\s*/i', '', (string) ($item['summary'] ?? '')));

        $task->update($due + ['title' => $title !== '' ? mb_substr($title, 0, 191) : $task->title]);
        GoogleTaskLink::updateOrCreate(['task_id' => $task->id, 'user_id' => $user->id], ['google_event_id' => $item['id'], 'etag' => $item['etag'] ?? null]);

        return true;
    }

    private function createPersonal(User $user, array $item): bool
    {
        $times = $this->times($item);
        if (! $times['starts_at']) {
            return false;
        }

        $event = CalendarEvent::create([
            'project_id' => null,
            'user_id' => $user->id,
            'kind' => 'other',
            'title' => mb_substr($item['summary'] ?? '(No title)', 0, 191),
            'description' => $item['description'] ?? null,
            'location' => isset($item['location']) ? mb_substr($item['location'], 0, 191) : null,
            ...$times,
            'reminders' => [],
        ]);
        GoogleEventLink::create(['event_id' => $event->id, 'user_id' => $user->id, 'google_event_id' => $item['id'], 'etag' => $item['etag'] ?? null]);

        return true;
    }

    /** @return array{starts_at: ?CarbonImmutable, ends_at: ?CarbonImmutable, all_day: bool} */
    private function times(array $item): array
    {
        $tz = config('app.display_timezone');
        if (isset($item['start']['date'])) {
            $start = CarbonImmutable::parse($item['start']['date'], $tz);
            $end = isset($item['end']['date']) ? CarbonImmutable::parse($item['end']['date'], $tz) : null;

            return ['starts_at' => $start->utc(), 'ends_at' => $end && $end->gt($start->addDay()) ? $end->utc() : null, 'all_day' => true];
        }
        if (isset($item['start']['dateTime'])) {
            return [
                'starts_at' => CarbonImmutable::parse($item['start']['dateTime'])->utc(),
                'ends_at' => isset($item['end']['dateTime']) ? CarbonImmutable::parse($item['end']['dateTime'])->utc() : null,
                'all_day' => false,
            ];
        }

        return ['starts_at' => null, 'ends_at' => null, 'all_day' => false];
    }
}

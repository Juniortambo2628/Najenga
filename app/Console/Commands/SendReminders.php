<?php

namespace App\Console\Commands;

use App\Models\CalendarEvent;
use App\Models\ReminderSent;
use App\Models\Task;
use App\Models\User;
use App\Notifications\ReminderNotification;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Every few minutes: the reminders now due, by email and WhatsApp as each
 * person chose — before each meeting, site visit
 * and flight (as each event sets, or its kind's defaults), and an hour before
 * a to-do due at a time. Each goes once; one missed by a late run still goes
 * within the grace period, never after the thing has started.
 */
class SendReminders extends Command
{
    protected $signature = 'reminders:send {--grace=30 : Minutes late a reminder may still go}';

    protected $description = 'Email the reminders now due for events and timed to-dos';

    /** A to-do due at a time: reminded this many minutes before. */
    public const TASK_MINUTES = 60;

    public function handle(): int
    {
        $now = CarbonImmutable::now();
        $grace = (int) $this->option('grace');
        $sent = 0;

        // Starting within the longest reminder there is (two weeks).
        CalendarEvent::with(['attendees', 'organizer', 'project'])
            ->where('starts_at', '>', $now)
            ->where('starts_at', '<=', $now->addMinutes(20160))
            ->each(function (CalendarEvent $event) use ($now, $grace, &$sent) {
                foreach ($event->reminderMinutes() as $minutes) {
                    $due = $event->starts_at->subMinutes($minutes);
                    if ($due->gt($now) || $due->lt($now->subMinutes($grace))) {
                        continue;
                    }
                    $people = $event->people()->reject(fn (User $p) => ($p->pivot?->response ?? null) === 'declined');
                    foreach ($people as $person) {
                        $sent += $this->remind($person, $event, $minutes);
                    }
                }
            });

        Task::open()->with(['assignee', 'creator', 'project'])
            ->whereNotNull('due_time')
            ->whereBetween('due_on', [$now->subDay()->toDateString(), $now->addDays(2)->toDateString()])
            ->each(function (Task $task) use ($now, $grace, &$sent) {
                $dueAt = $task->dueAt();
                $remindAt = $dueAt?->subMinutes(self::TASK_MINUTES);
                if (! $remindAt || $remindAt->gt($now) || $remindAt->lt($now->subMinutes($grace)) || $dueAt->lte($now)) {
                    return;
                }
                if ($person = $task->assignee ?? $task->creator) {
                    $sent += $this->remind($person, $task, self::TASK_MINUTES);
                }
            });

        $this->info("Reminders: {$sent} sent.");

        return self::SUCCESS;
    }

    private function remind(User $person, CalendarEvent|Task $item, int $minutes): int
    {
        if (ReminderNotification::channelsFor($person) === [] || ! ReminderSent::claim($item, $person, (string) $minutes)) {
            return 0;
        }
        $person->notify(new ReminderNotification($item, $minutes));

        return 1;
    }
}

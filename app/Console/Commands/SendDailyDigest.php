<?php

namespace App\Console\Commands;

use App\Models\CalendarEvent;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\ReminderSent;
use App\Models\Task;
use App\Models\TaskSuggestion;
use App\Models\User;
use App\Notifications\DailyDigestNotification;
use App\Notifications\EventInvitationNotification;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Each morning, to everyone who wants it and has something to hear about:
 * today's calendar, to-dos due today and overdue, and what is waiting.
 */
class SendDailyDigest extends Command
{
    protected $signature = 'digest:daily {--dry : Print who would get one without sending}';

    protected $description = "Email each person their day: calendar, to-dos due and overdue, what's waiting";

    public function handle(): int
    {
        $tz = config('app.display_timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $sent = 0;

        User::whereNotNull('email')->each(function (User $user) use ($today, $tz, &$sent) {
            if (! $user->preference('daily_digest')) {
                return;
            }
            $digest = $this->digestFor($user, $today, $tz);
            if (! $digest['events'] && ! $digest['due'] && ! $digest['overdue'] && ! $digest['suggestions'] && ! $digest['receipts']) {
                return;
            }
            if ($this->option('dry')) {
                $this->line("Would send to user #{$user->id}");
                $sent++;

                return;
            }
            if (ReminderSent::claim($user, $user, 'digest:' . $today->toDateString())) {
                $user->notify(new DailyDigestNotification($digest));
                $sent++;
            }
        });

        $this->info("Daily digest: {$sent} sent.");

        return self::SUCCESS;
    }

    /** @return array{date: string, events: array<int, string>, due: array<int, string>, overdue: array<int, string>, suggestions: int, receipts: int} */
    public function digestFor(User $user, CarbonImmutable $today, string $tz): array
    {
        $events = CalendarEvent::whereHas('attendees', fn ($q) => $q->where('users.id', $user->id)->where('event_attendees.response', '!=', 'declined'))
            ->where('starts_at', '>=', $today->utc())
            ->where('starts_at', '<', $today->addDay()->utc())
            ->with('project')
            ->orderBy('starts_at')
            ->get()
            ->map(fn (CalendarEvent $e) => ($e->all_day ? 'All day' : $e->starts_at->setTimezone($tz)->format('H:i')) . ' — ' . $e->title . ($e->location ? ', ' . $e->location : ''))
            ->all();

        // Theirs: assigned to them, or added by them and given to nobody.
        $mine = Task::open()->visibleTo($user)
            ->where(fn ($q) => $q->where('assignee_id', $user->id)->orWhere(fn ($q) => $q->whereNull('assignee_id')->where('user_id', $user->id)))
            ->with('project');
        $line = fn (Task $t) => $t->title . ($t->due_time ? ' at ' . substr($t->due_time, 0, 5) : '') . ($t->project ? ' (' . $t->project->name . ')' : '');

        $due = (clone $mine)->whereDate('due_on', $today->toDateString())->orderBy('due_time')->get()->map($line)->all();
        $overdue = (clone $mine)->whereDate('due_on', '<', $today->toDateString())->orderBy('due_on')->limit(10)->get()
            ->map(fn (Task $t) => $line($t) . ' — was due ' . $t->due_on->format('j M'))->all();

        $editable = collect(Project::rolesFor($user))->filter(fn ($r) => \App\Support\ProjectRole::canEdit($r))->keys();
        $receipts = $editable->isEmpty() ? 0 : Receipt::where('verification_status', 'pending')
            ->whereHas('expense', fn ($q) => $q->whereIn('project_id', $editable))->count();

        return [
            'date' => $today->format('l j F'),
            'events' => $events,
            'due' => $due,
            'overdue' => $overdue,
            'suggestions' => TaskSuggestion::waitingFor($user)->count(),
            'receipts' => $receipts,
        ];
    }
}

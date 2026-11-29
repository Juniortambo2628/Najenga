<?php

namespace App\Http\Controllers;

use App\Http\Page;
use App\Models\CalendarEvent;
use App\Models\Project;
use App\Models\ProjectTimeline;
use App\Models\Task;
use App\Traits\HasProjectScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * One month of everything with a date: meetings and flights, to-dos when
 * they are due, and the timeline's phases.
 */
class CalendarController extends Controller
{
    use HasProjectScope;

    public function index(Request $request)
    {
        $user = $request->user();
        $tz = config('app.display_timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $focus = $this->day($request->query('date')) ?? $today;

        // The weeks the month grid shows, Monday first.
        $from = $focus->startOfMonth()->startOfWeek(CarbonImmutable::MONDAY);
        $to = $focus->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY)->addDay()->startOfDay();
        $projects = $this->getClientProjects();

        $events = CalendarEvent::visibleTo($user)
            ->between($from->utc(), $to->utc())
            ->with(['attendees:id,first_name,last_name', 'project:id,name,client_id', 'organizer:id,first_name,last_name'])
            ->orderBy('starts_at')
            ->get()
            ->map(fn (CalendarEvent $event) => $this->presentEvent($event, $user, $tz));

        $tasks = Task::visibleTo($user)
            ->whereBetween('due_on', [$from->toDateString(), $to->subDay()->toDateString()])
            ->with(['assignee:id,first_name,last_name', 'project:id,name'])
            ->orderBy('due_on')->orderBy('due_time')
            ->get()
            ->map(fn (Task $task) => [
                'id' => $task->id,
                'project_id' => $task->project_id,
                'project_name' => $task->project?->name,
                'title' => $task->title,
                'date' => $task->due_on->toDateString(),
                'time' => $task->due_time ? substr($task->due_time, 0, 5) : null,
                'status' => $task->status,
                'assignee_name' => $task->assignee?->name,
            ]);

        $phases = ProjectTimeline::whereIn('project_id', $projects->pluck('id'))
            ->whereDate('start_date', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('end_date')->whereDate('start_date', '>=', $from->toDateString())->orWhereDate('end_date', '>=', $from->toDateString()))
            ->with('project:id,name')
            ->get()
            ->map(fn (ProjectTimeline $phase) => [
                'id' => $phase->id,
                'project_id' => $phase->project_id,
                'project_name' => $phase->project?->name,
                'title' => $phase->title,
                'start' => $phase->start_date?->toDateString(),
                'end' => ($phase->end_date ?? $phase->start_date)?->toDateString(),
                'status' => $phase->status,
            ]);

        $members = Project::whereIn('id', $projects->pluck('id'))->with(['users:id,first_name,last_name', 'client:id,first_name,last_name'])->get()
            ->mapWithKeys(fn (Project $project) => [$project->id => $project->members()->map(fn ($m) => ['id' => $m->id, 'name' => $m->name])->values()]);

        return Page::render('Calendar/Index', [
            'month' => $focus->format('Y-m'),
            'focus' => $focus->toDateString(),
            'today' => $today->toDateString(),
            'range' => ['from' => $from->toDateString(), 'to' => $to->subDay()->toDateString()],
            'events' => $events,
            'tasks' => $tasks,
            'phases' => $phases,
            'projects' => $projects,
            'members' => $members,
            'kinds' => CalendarEvent::KINDS,
            'google' => [
                'available' => \App\Services\Calendar\GoogleCalendar::configured(),
                'account' => $user->googleCalendar?->only(['google_email', 'last_synced_at', 'error']),
            ],
        ]);
    }

    private function day(?string $value): ?CarbonImmutable
    {
        if (! $value || ! preg_match('/^\d{4}-\d{2}(-\d{2})?$/', $value)) {
            return null;
        }

        return CarbonImmutable::parse(strlen($value) === 7 ? $value . '-01' : $value, config('app.display_timezone'))->startOfDay();
    }

    /** @return array<string, mixed> */
    private function presentEvent(CalendarEvent $event, $user, string $tz): array
    {
        $start = $event->starts_at->setTimezone($tz);
        $end = $event->ends_at?->setTimezone($tz);
        $mine = $event->attendees->firstWhere('id', $user->id);

        return [
            'id' => $event->id,
            'project_id' => $event->project_id,
            'project_name' => $event->project?->name,
            'kind' => $event->kind,
            'title' => $event->title,
            'description' => $event->description,
            'location' => $event->location,
            'all_day' => $event->all_day,
            'date' => $start->toDateString(),
            'start_time' => $event->all_day ? null : $start->format('H:i'),
            'end_time' => $event->all_day || ! $end ? null : $end->format('H:i'),
            'reminders' => $event->reminders,
            'organizer_name' => $event->organizer?->name,
            'attendees' => $event->attendees->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'response' => $a->pivot->response])->values(),
            'my_response' => $mine?->pivot->response,
            'can_update' => $user->can('update', $event),
        ];
    }
}

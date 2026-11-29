<?php

namespace App\Services\Calendar;

use App\Models\CalendarEvent;
use App\Models\Project;
use App\Models\TaskSuggestion;
use App\Models\User;
use Carbon\CarbonImmutable;

/** A suggested meeting or flight, put on the calendar with its finder attending. */
class EventFromSuggestion
{
    public function __construct(protected EventInvites $invites)
    {
    }

    /** @param  array{title: string, due_on: string, due_time: ?string}  $fields */
    public function create(TaskSuggestion $suggestion, Project $project, array $fields, User $by): CalendarEvent
    {
        $tz = config('app.display_timezone');
        $allDay = ! $fields['due_time'];
        $start = CarbonImmutable::parse($fields['due_on'] . ' ' . ($fields['due_time'] ?? '00:00'), $tz)->utc();

        $event = CalendarEvent::create([
            'project_id' => $project->id,
            'user_id' => $by->id,
            'kind' => $suggestion->kind === 'flight' ? 'flight' : 'meeting',
            'title' => $fields['title'],
            'description' => $suggestion->notes,
            'location' => $suggestion->location,
            'starts_at' => $start,
            'all_day' => $allDay,
            'sourceable_type' => $suggestion->sourceable_type,
            'sourceable_id' => $suggestion->sourceable_id,
        ]);
        $event->attendees()->attach($by->id, ['response' => 'accepted', 'responded_at' => now()]);
        $this->invites->created($event, $by);

        return $event;
    }
}

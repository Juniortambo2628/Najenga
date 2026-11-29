<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreEventRequest;
use App\Models\CalendarEvent;
use App\Models\Project;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Calendar\EventInvites;
use App\Services\Calendar\Ics;
use App\Traits\RespondsWithModel;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Meetings, site visits and flights: making them, inviting people, answering. */
class EventController extends Controller
{
    use RespondsWithModel;

    public function __construct(protected EventInvites $invites)
    {
    }

    public function store(StoreEventRequest $request)
    {
        $project = Project::findOrFail($request->integer('project_id'));
        abort_unless($project->userCanEdit($request->user()), 403, "You can't add to this project's calendar.");
        $attendees = $this->attendees($project, $request);

        $event = CalendarEvent::create([
            ...$request->safe()->only(['title', 'description', 'location']),
            ...$request->times(),
            'kind' => $request->input('kind', 'meeting'),
            'reminders' => $request->has('reminders') ? $request->input('reminders') : null,
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
        ]);
        // The organizer is going; everyone else is asked.
        $event->attendees()->attach($attendees->mapWithKeys(fn ($id) => [$id => [
            'response' => $id === $request->user()->id ? 'accepted' : 'pending',
            'responded_at' => $id === $request->user()->id ? now() : null,
        ]])->all());

        $this->invites->created($event, $request->user());
        ActivityLogger::log('event.created', sprintf('Scheduled "%s"', $event->title), $event);

        return $this->respondOrRedirect($request, $attendees->count() > 1 ? 'Scheduled, and the invites are on their way' : 'Scheduled', response()->json(['event' => $event], 201));
    }

    public function update(StoreEventRequest $request, CalendarEvent $event)
    {
        $this->authorize('update', $event);

        $before = [$event->starts_at?->toIso8601String(), $event->ends_at?->toIso8601String(), $event->all_day, $event->location];
        $event->update([
            ...$request->safe()->only(['title', 'description', 'location', 'kind']),
            ...$request->times(),
            ...($request->has('reminders') ? ['reminders' => $request->input('reminders')] : []),
        ]);
        $moved = $before !== [$event->starts_at?->toIso8601String(), $event->ends_at?->toIso8601String(), $event->all_day, $event->location];

        $added = [];
        if ($request->has('attendee_ids') && $event->project) {
            $wanted = $this->attendees($event->project, $request, $event->user_id ?? $request->user()->id);
            $current = $event->attendees()->pluck('users.id');
            $added = $wanted->diff($current)->values()->all();
            $removed = $current->diff($wanted)->reject(fn ($id) => $id === $event->user_id)->values();
            $event->attendees()->attach($added);
            if ($removed->isNotEmpty()) {
                $this->invites->removed($event, $request->user(), User::whereIn('id', $removed)->get());
                $event->attendees()->detach($removed->all());
            }
        }

        // Answers stand only for the time they were given for.
        if ($moved) {
            $event->attendees()->newPivotQuery()->where('user_id', '!=', $event->user_id)->update(['response' => 'pending', 'responded_at' => null]);
        }

        $this->invites->changed($event->fresh(), $request->user(), $added, $moved);

        return $this->respondOrRedirect($request, 'Saved', response()->json(['event' => $event->fresh()]));
    }

    public function destroy(Request $request, CalendarEvent $event)
    {
        $this->authorize('delete', $event);

        $this->invites->cancelled($event, $request->user());
        $event->delete();
        ActivityLogger::log('event.deleted', sprintf('Cancelled "%s"', $event->title));

        return $this->respondOrRedirect($request, 'Cancelled, and everyone invited has been told');
    }

    /** Accept, decline or maybe, from the calendar. */
    public function respond(Request $request, CalendarEvent $event)
    {
        $data = $request->validate(['response' => ['required', Rule::in(['accepted', 'declined', 'tentative'])]]);
        abort_unless($event->attendees()->where('users.id', $request->user()->id)->exists(), 403, 'You are not invited to this.');

        $this->answer($event, $request->user(), $data['response']);

        return $this->respondOrRedirect($request, ['accepted' => 'You\'re going', 'declined' => 'Declined', 'tentative' => 'Marked as maybe'][$data['response']]);
    }

    /** The Accept / Decline link in an invite email (signed, so no sign-in needed). */
    public function respondLink(Request $request, CalendarEvent $event, User $user, string $response)
    {
        abort_unless(in_array($response, ['accepted', 'declined', 'tentative'], true), 404);
        abort_unless($event->attendees()->where('users.id', $user->id)->exists(), 403);

        $this->answer($event, $user, $response);
        $date = $event->starts_at->setTimezone(config('app.display_timezone'))->toDateString();

        return redirect()->route('calendar.index', ['date' => $date])
            ->with('success', $response === 'declined' ? 'You declined "' . $event->title . '"' : 'You\'re going to "' . $event->title . '"');
    }

    /** The "add to calendar" file. */
    public function ics(Request $request, CalendarEvent $event, Ics $ics)
    {
        $this->authorize('view', $event);

        return response($ics->event($event, 'PUBLISH'), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . \Illuminate\Support\Str::slug($event->title ?: 'event') . '.ics"',
        ]);
    }

    private function answer(CalendarEvent $event, User $user, string $response): void
    {
        $event->attendees()->updateExistingPivot($user->id, ['response' => $response, 'responded_at' => now()]);
        if (class_exists(\App\Jobs\SyncEventToGoogle::class)) {
            \App\Jobs\SyncEventToGoogle::dispatchForPeople($event->fresh());
        }
    }

    /** @return \Illuminate\Support\Collection<int, int> the people to invite, the organizer included */
    private function attendees(Project $project, Request $request, ?int $organizerId = null): \Illuminate\Support\Collection
    {
        $members = $project->members()->pluck('id');
        $ids = collect($request->input('attendee_ids', []))->map(fn ($id) => (int) $id)->unique();
        if ($ids->contains(fn ($id) => ! $members->contains($id))) {
            throw ValidationException::withMessages(['attendee_ids' => 'Only people on the project can be invited.']);
        }

        return $ids->push($organizerId ?? $request->user()->id)->unique()->values();
    }
}

<?php

namespace App\Policies;

use App\Models\CalendarEvent;
use App\Models\User;
use App\Support\ProjectRole;

/**
 * Everyone on the project, and everyone invited, sees an event; its organizer
 * and the project's editors change it. A personal event (no project) is its
 * organizer's.
 */
class EventPolicy
{
    public function view(User $user, CalendarEvent $event): bool
    {
        return (int) $event->user_id === (int) $user->id
            || ($event->project && $event->project->roleFor($user) !== null)
            || $event->attendees()->where('users.id', $user->id)->exists();
    }

    public function update(User $user, CalendarEvent $event): bool
    {
        return (int) $event->user_id === (int) $user->id
            || ($event->project && ProjectRole::canEdit($event->project->roleFor($user)));
    }

    public function delete(User $user, CalendarEvent $event): bool
    {
        return $this->update($user, $event);
    }
}

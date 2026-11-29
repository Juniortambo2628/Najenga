<?php

namespace App\Services\Calendar;

use App\Models\CalendarEvent;
use App\Models\User;
use App\Notifications\EventInvitationNotification;
use Illuminate\Support\Collection;

/**
 * Who hears about an event and when: invites when it is made or someone is
 * added, a changed invite when its time or place moves, a cancellation when
 * it goes. Then its copies in people's Google Calendars follow.
 */
class EventInvites
{
    public function created(CalendarEvent $event, User $by): void
    {
        $this->send($event->load('attendees', 'project', 'organizer')->attendees, $event, $by, 'invite');
        $this->sync($event);
    }

    /**
     * @param  array<int, int>  $added  people newly invited
     * @param  bool  $moved  its time or place changed
     */
    public function changed(CalendarEvent $event, User $by, array $added, bool $moved): void
    {
        $event->load('attendees', 'project', 'organizer');
        if ($moved || $added) {
            $event->increment('sequence');
        }
        $this->send($event->attendees->whereIn('id', $added), $event, $by, 'invite');
        if ($moved) {
            $this->send($event->attendees->whereNotIn('id', $added), $event, $by, 'update');
        }
        $this->sync($event);
    }

    /** @param  Collection<int, User>  $removed  people taken off it, who hear it's off */
    public function removed(CalendarEvent $event, User $by, Collection $removed): void
    {
        $this->send($removed, $event, $by, 'cancel');
        $this->unsync($event, $removed);
    }

    /** Before deleting: everyone invited hears it's off. */
    public function cancelled(CalendarEvent $event, User $by): void
    {
        $event->load('attendees', 'project', 'organizer');
        $event->increment('sequence');
        $this->send($event->attendees, $event, $by, 'cancel');
        $this->unsync($event, $event->people());
    }

    private function send(Collection $people, CalendarEvent $event, User $by, string $type): void
    {
        $people->reject(fn (User $p) => $p->id === $by->id)
            ->each(fn (User $p) => $p->notify(new EventInvitationNotification($event, $by, $type)));
    }

    private function sync(CalendarEvent $event): void
    {
        if (class_exists(\App\Jobs\SyncEventToGoogle::class)) {
            \App\Jobs\SyncEventToGoogle::dispatchForPeople($event);
        }
    }

    private function unsync(CalendarEvent $event, Collection $people): void
    {
        if (class_exists(\App\Jobs\SyncEventToGoogle::class)) {
            \App\Jobs\SyncEventToGoogle::removeForPeople($event, $people);
        }
    }
}

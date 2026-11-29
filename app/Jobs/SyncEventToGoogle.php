<?php

namespace App\Jobs;

use App\Models\CalendarEvent;
use App\Models\GoogleCalendarAccount;
use App\Models\GoogleEventLink;
use App\Services\Calendar\GoogleAccessRevoked;
use App\Services\Calendar\GoogleCalendar;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * Brings one person's Google copy of an event in line with Najenga: puts it
 * there, updates it, or (when they declined, were taken off, or it was
 * cancelled) takes it out.
 */
class SyncEventToGoogle implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    /**
     * @param  int  $userId  whose calendar
     * @param  int|null  $eventId  null when the event is gone: $googleId is removed
     */
    public function __construct(public int $userId, public ?int $eventId, public ?string $googleId = null)
    {
    }

    /** Every connected person on the event: their copy updated. */
    public static function dispatchForPeople(CalendarEvent $event): void
    {
        $people = $event->loadMissing(['attendees', 'organizer'])->people()->pluck('id');
        GoogleCalendarAccount::whereIn('user_id', $people)->pluck('user_id')
            ->each(fn ($userId) => static::dispatch($userId, $event->id));
    }

    /** These people's copies taken out (taken off it, or it's cancelled). */
    public static function removeForPeople(CalendarEvent $event, Collection $people): void
    {
        GoogleEventLink::where('event_id', $event->id)
            ->whereIn('user_id', $people->pluck('id'))
            ->get()
            ->each(function (GoogleEventLink $link) {
                static::dispatch($link->user_id, null, $link->google_event_id);
                $link->delete();
            });
    }

    public function handle(GoogleCalendar $google): void
    {
        $account = GoogleCalendarAccount::where('user_id', $this->userId)->first();
        if (! $account) {
            return;
        }

        try {
            $event = $this->eventId ? CalendarEvent::with(['attendees', 'project', 'organizer'])->find($this->eventId) : null;
            $link = $this->eventId ? GoogleEventLink::where('event_id', $this->eventId)->where('user_id', $this->userId)->first() : null;

            $attendee = $event?->attendees->firstWhere('id', $this->userId);
            $belongs = $event && ((int) $event->user_id === $this->userId || ($attendee && $attendee->pivot->response !== 'declined'));

            if (! $belongs) {
                if ($googleId = $this->googleId ?? $link?->google_event_id) {
                    $google->delete($account, $googleId);
                }
                $link?->delete();

                return;
            }

            $copy = $google->upsert($account, $event, $link?->google_event_id);
            GoogleEventLink::updateOrCreate(
                ['event_id' => $event->id, 'user_id' => $this->userId],
                ['google_event_id' => $copy['id'], 'etag' => $copy['etag']],
            );
            $account->update(['error' => null]);
        } catch (GoogleAccessRevoked $e) {
            $account->update(['error' => $e->getMessage()]);
        }
    }
}

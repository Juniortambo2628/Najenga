<?php

namespace App\Notifications;

use App\Models\CalendarEvent;
use App\Models\User;
use App\Services\Calendar\Ics;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * A meeting invite, a change to one, or its cancellation: an email with the
 * calendar file attached (so it lands in any calendar app) and links to
 * accept or decline, plus an in-app notification.
 */
class EventInvitationNotification extends Notification
{
    use Queueable;

    /** @param  'invite'|'update'|'cancel'  $type */
    public function __construct(public CalendarEvent $event, public User $by, public string $type = 'invite')
    {
    }

    public function via(object $notifiable): array
    {
        return ! $notifiable instanceof User || $notifiable->preference('email_updates') ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $event = $this->event;
        $when = self::when($event);
        $subject = match ($this->type) {
            'update' => 'Changed: ',
            'cancel' => 'Cancelled: ',
            default => 'Invitation: ',
        } . $event->title . ' — ' . $when;

        $mail = (new MailMessage)
            ->subject($subject)
            ->line(match ($this->type) {
                'update' => sprintf('%s changed "%s".', $this->by->name, $event->title),
                'cancel' => sprintf('%s cancelled "%s".', $this->by->name, $event->title),
                default => sprintf('%s invited you to "%s".', $this->by->name, $event->title),
            })
            ->line('**When:** ' . $when);

        if ($event->location) {
            $mail->line('**Where:** ' . $event->location);
        }
        if ($event->project) {
            $mail->line('**Project:** ' . $event->project->name);
        }
        if ($event->description && $this->type !== 'cancel') {
            $mail->line($event->description);
        }

        if ($this->type !== 'cancel' && $notifiable instanceof User && $event->attendees->contains('id', $notifiable->id)) {
            $mail->action('Accept', self::responseUrl($event, $notifiable, 'accepted'))
                ->line('Can\'t make it? [Decline](' . self::responseUrl($event, $notifiable, 'declined') . ')');
        }

        return $mail->attachData(
            app(Ics::class)->event($event, $this->type === 'cancel' ? 'CANCEL' : 'REQUEST', $notifiable instanceof User ? $notifiable : null),
            'invite.ics',
            ['mime' => 'text/calendar; charset=UTF-8; method=' . ($this->type === 'cancel' ? 'CANCEL' : 'REQUEST')],
        );
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => match ($this->type) { 'update' => 'Meeting changed', 'cancel' => 'Meeting cancelled', default => 'Meeting invite' },
            'body' => sprintf('%s — %s', $this->event->title, self::when($this->event)),
            'action_url' => route('calendar.index', ['date' => $this->event->starts_at->setTimezone(config('app.display_timezone'))->toDateString()], false),
            'type' => 'event',
            'user_name' => $this->by->name,
            'user_avatar' => null,
        ];
    }

    /** A signed link that answers the invite without signing in first. */
    public static function responseUrl(CalendarEvent $event, User $user, string $response): string
    {
        return URL::temporarySignedRoute('events.respond-link', $event->endsAt()->addDay(), [
            'event' => $event->id, 'user' => $user->id, 'response' => $response,
        ]);
    }

    /** "Friday 31 July 2026, 18:00–19:05 (EAT)" in the display timezone. */
    public static function when(CalendarEvent $event): string
    {
        $tz = config('app.display_timezone');
        $start = $event->starts_at->setTimezone($tz);
        if ($event->all_day) {
            return $start->format('l j F Y') . ', all day';
        }
        $end = $event->endsAt()->setTimezone($tz);

        return $start->format('l j F Y, H:i') . '–' . ($end->isSameDay($start) ? $end->format('H:i') : $end->format('j M H:i')) . ' (' . $start->format('T') . ')';
    }
}

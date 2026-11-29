<?php

namespace App\Notifications;

use App\Models\CalendarEvent;
use App\Models\Task;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** "Your flight to MBA is in 3 hours", "Book the crane is due at 14:30". */
class ReminderNotification extends Notification
{
    use Queueable;

    public function __construct(public CalendarEvent|Task $item, public int $minutesBefore)
    {
    }

    public function via(object $notifiable): array
    {
        return array_merge(['database'], self::channelsFor($notifiable));
    }

    /** The ways this person wants reminders that can reach them: email, WhatsApp. */
    public static function channelsFor(object $notifiable): array
    {
        if (! $notifiable instanceof \App\Models\User) {
            return ['mail'];
        }

        return array_values(array_filter([
            $notifiable->email && $notifiable->preference('email_reminders') ? 'mail' : null,
            $notifiable->preference('whatsapp_reminders') && Channels\WhatsAppChannel::reachable($notifiable) ? Channels\WhatsAppChannel::class : null,
        ]));
    }

    /**
     * The WhatsApp message: plain text inside the 24-hour window, else the
     * reminder template's two fields ({{1}} what, {{2}} when and where).
     *
     * @return array{text: string, params: array<int, string>}
     */
    public function toWhatsApp(object $notifiable): array
    {
        $item = $this->item;
        if ($item instanceof CalendarEvent) {
            $when = EventInvitationNotification::when($item) . ($item->location ? ' at ' . $item->location : '');
        } else {
            $when = 'due ' . $item->due_on->format('l j F') . ($item->due_time ? ' at ' . substr($item->due_time, 0, 5) : '');
        }

        return [
            'text' => "⏰ {$this->headline()}\n{$when}\n" . $this->url(absolute: true),
            'params' => [$item->title, ucfirst(self::inWords($this->minutesBefore)) . ', ' . $when],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $item = $this->item;
        $mail = (new MailMessage)->subject($this->headline());

        if ($item instanceof CalendarEvent) {
            $mail->line('**' . $item->title . '**')
                ->line('**When:** ' . EventInvitationNotification::when($item));
            if ($item->location) {
                $mail->line('**Where:** ' . $item->location);
            }
            if ($item->kind === 'flight') {
                $mail->line('Have your ID and booking reference ready, and leave time to get to the airport.');
            }
            if ($item->description) {
                $mail->line($item->description);
            }

            return $mail->action('Open the calendar', $this->url(absolute: true));
        }

        $mail->line('**' . $item->title . '**')
            ->line('Due ' . $item->due_on->format('l j F') . ($item->due_time ? ' at ' . substr($item->due_time, 0, 5) : '') . ($item->project ? ' — ' . $item->project->name : ''));
        if ($item->notes) {
            $mail->line(\App\Services\Mentions::plain($item->notes));
        }

        return $mail->action('Open the to-do list', $this->url(absolute: true));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->headline(),
            'body' => $this->item->title,
            'action_url' => $this->url(absolute: false),
            'type' => 'reminder',
            'user_name' => null,
            'user_avatar' => null,
        ];
    }

    private function headline(): string
    {
        $in = self::inWords($this->minutesBefore);
        if ($this->item instanceof CalendarEvent) {
            return ($this->item->kind === 'flight' ? 'Flight ' : 'Coming up ') . $in . ': ' . $this->item->title;
        }

        return 'Due ' . $in . ': ' . $this->item->title;
    }

    private function url(bool $absolute): string
    {
        if ($this->item instanceof CalendarEvent) {
            return route('calendar.index', ['date' => $this->item->starts_at->setTimezone(config('app.display_timezone'))->toDateString()], $absolute);
        }

        return route('tasks.index', ['task' => $this->item->id], $absolute);
    }

    /** 1440 → "tomorrow", 180 → "in 3 hours", 30 → "in 30 minutes". */
    public static function inWords(int $minutes): string
    {
        return match (true) {
            $minutes === 0 => 'now',
            $minutes >= 1440 && $minutes % 1440 === 0 => $minutes === 1440 ? 'tomorrow' : 'in ' . ($minutes / 1440) . ' days',
            $minutes >= 60 && $minutes % 60 === 0 => 'in ' . ($minutes / 60) . ' hour' . ($minutes === 60 ? '' : 's'),
            default => 'in ' . $minutes . ' minutes',
        };
    }
}

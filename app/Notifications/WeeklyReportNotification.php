<?php

namespace App\Notifications;

use App\Models\User;
use App\Models\WeeklyReport;
use App\Notifications\Channels\WhatsAppChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A project's weekly report, to the people on it: in the app, by email, and
 * on WhatsApp to those who wrote to the business in the last 24 hours (Meta
 * delivers a business's own message outside that window only as an approved
 * template, and Najenga has none for reports yet).
 */
class WeeklyReportNotification extends Notification
{
    use Queueable;

    public function __construct(public WeeklyReport $report)
    {
    }

    public function via(object $notifiable): array
    {
        if (! $notifiable instanceof User) {
            return ['mail'];
        }

        return array_values(array_filter([
            'database',
            $notifiable->email && $notifiable->preference('email_updates') ? 'mail' : null,
            WhatsAppChannel::reachable($notifiable) && WhatsAppChannel::inWindow($notifiable) ? WhatsAppChannel::class : null,
        ]));
    }

    public function headline(): string
    {
        return sprintf('%s: the week of %s', $this->report->project->name, $this->report->week_start->format('j F'));
    }

    public function url(bool $absolute = false): string
    {
        return route('reports.show', $this->report, $absolute);
    }

    public function overall(): string
    {
        return $this->report->summary['overall'] ?? 'This week\'s spending, photos, checkpoints and issues, zone by zone.';
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Weekly report',
            'body' => $this->headline(),
            'action_url' => $this->url(),
            'type' => 'report',
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->headline())
            ->line($this->overall())
            ->action('Read the report', $this->url(absolute: true));
    }

    /** No template fields: this goes only inside the 24-hour window, as plain text. */
    public function toWhatsApp(object $notifiable): array
    {
        return ['text' => "📋 {$this->headline()}\n\n{$this->overall()}\n\n".$this->url(absolute: true), 'params' => null];
    }
}

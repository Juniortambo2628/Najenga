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
 * on WhatsApp: as plain text to those who wrote to the business in the last
 * 24 hours, and to the others through the report template
 * (META_WHATSAPP_REPORT_TEMPLATE) once Meta has approved one.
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
            WhatsAppChannel::reachable($notifiable) && (self::template() || WhatsAppChannel::inWindow($notifiable)) ? WhatsAppChannel::class : null,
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

    /** The approved report template (META_WHATSAPP_REPORT_TEMPLATE), if there is one. */
    public static function template(): ?string
    {
        return config('services.meta.whatsapp_report_template') ?: null;
    }

    /**
     * Plain text inside the 24-hour window; outside it the report template's
     * fields ({{1}} project and week, {{2}} summary, {{3}} link), or nothing
     * when there is no template.
     */
    public function toWhatsApp(object $notifiable): array
    {
        $text = "📋 {$this->headline()}\n\n{$this->overall()}\n\n".$this->url(absolute: true);
        if (! self::template()) {
            return ['text' => $text, 'params' => null];
        }

        // Template fields can't hold new lines or long runs of spaces.
        $summary = mb_substr(preg_replace('/\s+/', ' ', $this->overall()), 0, 900);

        return ['text' => $text, 'template' => self::template(), 'params' => [$this->headline(), $summary, $this->url(absolute: true)]];
    }
}

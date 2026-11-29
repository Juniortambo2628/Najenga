<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The morning email: today's calendar, what's due, what's late, what's waiting. */
class DailyDigestNotification extends Notification
{
    use Queueable;

    /**
     * @param  array{date: string, events: array, due: array, overdue: array, suggestions: int, receipts: int}  $digest
     */
    public function __construct(public array $digest)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $d = $this->digest;
        $mail = (new MailMessage)
            ->subject('Your day — ' . $d['date'])
            ->greeting('Good morning' . (isset($notifiable->first_name) ? ', ' . $notifiable->first_name : '') . '.');

        if ($d['events']) {
            $mail->line('**On your calendar today**');
            foreach ($d['events'] as $line) {
                $mail->line('• ' . $line);
            }
        }
        if ($d['due']) {
            $mail->line('**Due today**');
            foreach ($d['due'] as $line) {
                $mail->line('• ' . $line);
            }
        }
        if ($d['overdue']) {
            $mail->line('**Overdue**');
            foreach ($d['overdue'] as $line) {
                $mail->line('• ' . $line);
            }
        }
        $waiting = array_filter([
            $d['suggestions'] ? $d['suggestions'] . ' suggested to-do' . ($d['suggestions'] > 1 ? 's' : '') . ' found in your uploads' : null,
            $d['receipts'] ? $d['receipts'] . ' receipt' . ($d['receipts'] > 1 ? 's' : '') . ' waiting for a check' : null,
        ]);
        if ($waiting) {
            $mail->line('**Waiting for you**');
            foreach ($waiting as $line) {
                $mail->line('• ' . $line);
            }
        }

        return $mail->action('Open your to-do list', route('tasks.index'))
            ->line('You can turn this email off in Settings → Currency & notifications.');
    }
}

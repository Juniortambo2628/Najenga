<?php

namespace App\Notifications;

use App\Models\Receipt;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells whoever uploaded a receipt that it was rejected, and why. */
class ReceiptRejectedNotification extends Notification
{
    use Queueable;

    public function __construct(public Receipt $receipt, public User $reviewer)
    {
    }

    public function via(object $notifiable): array
    {
        $wantsEmail = ! $notifiable instanceof User || $notifiable->preference('email_updates');

        return $wantsEmail ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $expense = $this->receipt->expense;

        return (new MailMessage)
            ->subject('A receipt you uploaded was rejected')
            ->line(sprintf('%s rejected the receipt for "%s".', $this->reviewer->name, $expense?->title ?? $this->receipt->original_name))
            ->line('Reason: ' . $this->receipt->rejection_reason)
            ->action('Open the receipt', route('receipts.show', $this->receipt->id))
            ->line('Upload a clearer copy, or correct the expense, then ask for it to be checked again.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Receipt rejected',
            'body' => sprintf('%s rejected your receipt for "%s": %s', $this->reviewer->name, $this->receipt->expense?->title ?? $this->receipt->original_name, $this->receipt->rejection_reason),
            'action_url' => route('receipts.show', $this->receipt->id, false),
            'type' => 'receipt',
            'user_name' => $this->reviewer->name,
            'user_avatar' => null,
        ];
    }
}

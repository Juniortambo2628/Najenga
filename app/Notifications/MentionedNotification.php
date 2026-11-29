<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Someone @mentioned you in a comment or a to-do. */
class MentionedNotification extends Notification
{
    use Queueable;

    /**
     * @param  string  $where  what it was on: 'a comment on the photo "Slab"'
     * @param  string  $excerpt  the text, mentions as plain names
     */
    public function __construct(public User $by, public string $where, public string $excerpt, public string $url)
    {
    }

    public function via(object $notifiable): array
    {
        return ! $notifiable instanceof User || $notifiable->preference('email_updates') ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(sprintf('%s mentioned you', $this->by->name))
            ->line(sprintf('%s mentioned you in %s:', $this->by->name, $this->where))
            ->line('"' . $this->excerpt . '"')
            ->action('Open it', url($this->url));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => sprintf('%s mentioned you', $this->by->name),
            'body' => $this->excerpt,
            'action_url' => $this->url,
            'type' => 'mention',
            'user_name' => $this->by->name,
            'user_avatar' => null,
        ];
    }
}

<?php

namespace App\Notifications;

use App\Models\Task;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A to-do was given to you. */
class TaskAssignedNotification extends Notification
{
    use Queueable;

    public function __construct(public Task $task, public User $by)
    {
    }

    public function via(object $notifiable): array
    {
        return ! $notifiable instanceof User || $notifiable->preference('email_updates') ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(sprintf('To-do for you: %s', $this->task->title))
            ->line(sprintf('%s gave you a to-do on %s:', $this->by->name, $this->task->project?->name ?? 'a project'))
            ->line('**' . $this->task->title . '**');

        if ($due = $this->task->due_on) {
            $mail->line('Due ' . $due->format('l j F Y') . ($this->task->due_time ? ' at ' . substr($this->task->due_time, 0, 5) : ''));
        }

        return $mail->action('Open the to-do list', route('tasks.index', ['task' => $this->task->id]));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'To-do for you',
            'body' => sprintf('%s gave you "%s"', $this->by->name, $this->task->title),
            'action_url' => route('tasks.index', ['task' => $this->task->id], false),
            'type' => 'task',
            'user_name' => $this->by->name,
            'user_avatar' => null,
        ];
    }
}

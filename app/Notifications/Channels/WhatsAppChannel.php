<?php

namespace App\Notifications\Channels;

use App\Models\User;
use App\Models\WhatsAppLog;
use App\Services\WhatsAppMessageService;
use Illuminate\Notifications\Notification;

/**
 * Notifications by WhatsApp, to people who verified their number.
 *
 * Meta delivers a plain message only within 24 hours of the person's last
 * message to the business; outside that window only an approved template
 * gets through. So: plain text inside the window, the reminder template
 * (META_WHATSAPP_REMINDER_TEMPLATE) outside it, and nothing when there is no
 * template — the email still goes.
 *
 * A notification sent this way has toWhatsApp(): ['text' => …, 'params' => […]],
 * and 'template' when it has its own (else the reminder template); params
 * null means plain text inside the window only.
 */
class WhatsAppChannel
{
    public const WINDOW_HOURS = 24;

    public function __construct(protected WhatsAppMessageService $whatsapp)
    {
    }

    public static function reachable(object $notifiable): bool
    {
        return $notifiable instanceof User
            && $notifiable->whatsapp_verified_at !== null
            && ($notifiable->whatsapp_wa_id || $notifiable->phone)
            && config('services.meta.whatsapp_access_token')
            && config('services.meta.whatsapp_phone_number_id');
    }

    public function send(object $notifiable, Notification $notification): bool
    {
        if (! self::reachable($notifiable) || ! method_exists($notification, 'toWhatsApp')) {
            return false;
        }
        $message = $notification->toWhatsApp($notifiable);
        $to = $notifiable->whatsapp_wa_id ?: $notifiable->phone;

        if (self::inWindow($notifiable)) {
            return $this->whatsapp->send($to, $message['text']);
        }

        // A message with no template fields goes only inside the window.
        if (($message['params'] ?? null) === null) {
            return false;
        }

        $template = $message['template'] ?? config('services.meta.whatsapp_reminder_template');
        if (! $template) {
            return false;
        }

        return $this->whatsapp->sendTemplate($to, $template, config('services.meta.whatsapp_template_language', 'en'), $message['params'], $message['text']);
    }

    /** They wrote to the business in the last 24 hours. */
    public static function inWindow(User $user): bool
    {
        return WhatsAppLog::where('user_id', $user->id)
            ->where('direction', 'inbound')
            ->where('timestamp', '>=', now()->subHours(self::WINDOW_HOURS))
            ->exists();
    }
}

<?php

namespace App\Services;

use App\Models\WhatsAppLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppMessageService
{
    /**
     * Send a WhatsApp text message via the Meta Cloud API.
     *
     * Returns true only when Meta accepted the message.
     */
    public function send(?string $to, string $text): bool
    {
        return $this->post($to, ['type' => 'text', 'text' => ['body' => $text]], $text);
    }

    /**
     * Send an approved message template (needed to start a conversation:
     * outside the 24 hours after someone last wrote, Meta only delivers
     * templates). $params fill the body's {{1}}, {{2}}, … in order.
     */
    public function sendTemplate(?string $to, string $template, string $language, array $params, string $logText): bool
    {
        return $this->post($to, [
            'type' => 'template',
            'template' => [
                'name' => $template,
                'language' => ['code' => $language],
                'components' => [[
                    'type' => 'body',
                    'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => mb_substr((string) $p, 0, 1000)], array_values($params)),
                ]],
            ],
        ], $logText);
    }

    /** @param  array<string, mixed>  $message  the type and its body, as Meta's API takes them */
    private function post(?string $to, array $message, string $logText): bool
    {
        $text = $logText;
        try {
            $phoneNumberId = config('services.meta.whatsapp_phone_number_id');
            $accessToken = config('services.meta.whatsapp_access_token');

            if (!$phoneNumberId || !$accessToken) {
                Log::warning('WhatsApp credentials not configured');
                return false;
            }

            // Normalize phone number. A null/empty phone (users matched via
            // whatsapp_wa_id have no requirement to fill in phone) must skip
            // the send: the previous `string $to` signature turned that into
            // an uncaught TypeError that 500'd the webhook.
            $digits = preg_replace('/[^\d]/', '', (string) $to);
            if ($digits === '') {
                Log::info('WhatsApp message skipped: recipient has no usable phone number');
                return false;
            }

            $to = '+' . $digits;

            $response = Http::withToken($accessToken)
                ->post("https://graph.facebook.com/v18.0/{$phoneNumberId}/messages", [
                    'messaging_product' => 'whatsapp',
                    'to' => $to,
                    ...$message,
                ]);

            if ($response->failed()) {
                Log::error('Failed to send WhatsApp message: ' . $response->body());

                WhatsAppLog::create([
                    'phone_number' => $to,
                    'message' => $text,
                    'direction' => 'outbound',
                    'status' => 'failed',
                    'error_message' => $response->body(),
                    'timestamp' => now(),
                ]);

                return false;
            }

            WhatsAppLog::create([
                'phone_number' => $to,
                'message' => $text,
                'direction' => 'outbound',
                'status' => 'sent',
                'timestamp' => now(),
            ]);

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to send WhatsApp message: ' . $e->getMessage());

            return false;
        }
    }
}

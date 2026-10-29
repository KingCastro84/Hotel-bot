<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppCloudService
{
    public function isEnabled(): bool
    {
        return (bool) config('services.whatsapp.send_enabled');
    }

    private function endpoint(): string
    {
        return sprintf(
            'https://graph.facebook.com/%s/%s/messages',
            config('services.whatsapp.graph_version', 'v20.0'),
            config('services.whatsapp.phone_number_id')
        );
    }

    /**
     * Send a plain text message. Returns the WhatsApp message id on success, null otherwise.
     * When WHATSAPP_SEND_ENABLED=false (local testing) nothing is sent.
     */
    public function sendText(string $to, string $body): ?string
    {
        if (! $this->isEnabled()) {
            Log::info('WhatsApp send skipped (sending disabled)', ['to' => $to]);
            return null;
        }

        if (empty(config('services.whatsapp.access_token')) || empty(config('services.whatsapp.phone_number_id'))) {
            Log::error('WhatsApp access token or phone number id is not configured.');
            return null;
        }

        $response = Http::withToken(config('services.whatsapp.access_token'))
            ->timeout(15)
            ->post($this->endpoint(), [
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                => $to,
                'type'              => 'text',
                'text'              => [
                    'preview_url' => false,
                    'body'        => mb_substr($body, 0, 4096),
                ],
            ]);

        if ($response->failed()) {
            Log::error('WhatsApp send failed', [
                'to'     => $to,
                'status' => $response->status(),
                'body'   => $response->json(),
            ]);
            return null;
        }

        return $response->json('messages.0.id');
    }

    /**
     * Mark an inbound message as read (blue ticks for the user).
     */
    public function markAsRead(string $messageId): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        Http::withToken(config('services.whatsapp.access_token'))
            ->timeout(10)
            ->post($this->endpoint(), [
                'messaging_product' => 'whatsapp',
                'status'            => 'read',
                'message_id'        => $messageId,
            ]);
    }
}

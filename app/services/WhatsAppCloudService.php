<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppCloudService
{
    /** @var array{status: ?int, code: ?int, message: string}|null */
    private ?array $lastError = null;

    public function isEnabled(): bool
    {
        return (bool) config('services.whatsapp.send_enabled');
    }

    /** What went wrong with the most recent send or check, or null when it worked. */
    public function lastError(): ?array
    {
        return $this->lastError;
    }

    private function base(): string
    {
        return sprintf(
            'https://graph.facebook.com/%s/%s',
            config('services.whatsapp.graph_version', 'v20.0'),
            config('services.whatsapp.phone_number_id')
        );
    }

    private function credentialsPresent(): bool
    {
        return ! empty(config('services.whatsapp.access_token')) && ! empty(config('services.whatsapp.phone_number_id'));
    }

    /**
     * Send a plain text message. Returns the WhatsApp message id on success, null otherwise.
     * When WHATSAPP_SEND_ENABLED=false (local testing) nothing is sent.
     */
    public function sendText(string $to, string $body): ?string
    {
        return $this->send($to, [
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body'        => mb_substr($body, 0, 4096),
            ],
        ]);
    }

    /**
     * Send an approved template. Meta's built-in "hello_world" works on every account and is
     * the standard way to check that a number can receive messages.
     */
    public function sendTemplate(string $to, string $name = 'hello_world', string $language = 'en_US'): ?string
    {
        return $this->send($to, [
            'type'     => 'template',
            'template' => [
                'name'     => $name,
                'language' => ['code' => $language],
            ],
        ]);
    }

    /**
     * Ask Meta about the configured phone number. Used to check the token and phone number id.
     *
     * @return array{ok: bool, data?: array, error?: array}
     */
    public function phoneNumberInfo(): array
    {
        $this->lastError = null;

        $response = Http::withToken(config('services.whatsapp.access_token'))
            ->timeout(15)
            ->get($this->base(), ['fields' => 'display_phone_number,verified_name,quality_rating']);

        if ($response->failed()) {
            $this->lastError = $this->errorFrom($response);

            return ['ok' => false, 'error' => $this->lastError];
        }

        return ['ok' => true, 'data' => (array) $response->json()];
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
            ->post($this->base() . '/messages', [
                'messaging_product' => 'whatsapp',
                'status'            => 'read',
                'message_id'        => $messageId,
            ]);
    }

    private function send(string $to, array $content): ?string
    {
        $this->lastError = null;

        if (! $this->isEnabled()) {
            Log::info('WhatsApp send skipped (sending disabled)', ['to' => $to]);

            return null;
        }

        if (! $this->credentialsPresent()) {
            Log::error('WhatsApp access token or phone number id is not configured.');
            $this->lastError = ['status' => null, 'code' => null, 'message' => 'The access token or phone number id is not configured.'];

            return null;
        }

        $response = Http::withToken(config('services.whatsapp.access_token'))
            ->timeout(15)
            ->post($this->base() . '/messages', array_merge([
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                => $to,
            ], $content));

        if ($response->failed()) {
            $this->lastError = $this->errorFrom($response);

            Log::error('WhatsApp send failed', ['to' => $to, 'error' => $this->lastError]);

            return null;
        }

        return $response->json('messages.0.id');
    }

    private function errorFrom(Response $response): array
    {
        return [
            'status'  => $response->status(),
            'code'    => $response->json('error.code') !== null ? (int) $response->json('error.code') : null,
            'message' => (string) ($response->json('error.message') ?? ('HTTP ' . $response->status())),
        ];
    }
}

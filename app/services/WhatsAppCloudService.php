<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppCloudService
{
    public function isEnabled(): bool
    {
        return !empty(env('WHATSAPP_TOKEN'));
    }

    public function sendText(string $recipientPhone, string $messageText): ?string
    {
        $token = env('WHATSAPP_TOKEN');
        $phoneId = env('WHATSAPP_PHONE_ID', '1412812195246859');

        if (!$token) {
            Log::error("WHATSAPP_TOKEN is not set in .env file.");
            return null;
        }

        $url = "https://graph.facebook.com/v20.0/{$phoneId}/messages";

        $response = Http::withToken($token)->post($url, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $recipientPhone,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $messageText,
            ],
        ]);

        $responseData = $response->json();
        Log::info("Migingo Guide Outbound Response: ", $responseData ?? []);

        return $responseData['messages'][0]['id'] ?? null;
    }
}
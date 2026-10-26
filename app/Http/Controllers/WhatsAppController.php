<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppController extends Controller
{
    public function verifyWebhook(Request $request): Response
    {
        $verifyToken = 'migingo_guide_secret_token_123';

        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        if ($mode === 'subscribe' && $token === $verifyToken) {
            return response($challenge, 200);
        }

        return response('Forbidden', 403);
    }

    public function handleWebhook(Request $request)
    {
        $data = $request->all();
        Log::info('WhatsApp Webhook Received:', $data);

        $entry = $data['entry'][0] ?? null;
        $change = $entry['changes'][0] ?? null;
        $value = $change['value'] ?? null;

        if (isset($value['messages'][0])) {
            $message = $value['messages'][0];
            $senderPhone = $message['from']; // e.g., 254757277149
            $messageBody = $message['text']['body'] ?? '';
            
            // Automatically use your Phone Number ID (with fallback protection)
            $incomingId = $value['metadata']['phone_number_id'] ?? '';
            $phoneNumberId = (empty($incomingId) || $incomingId === 'YOUR_META_PHONE_NUMBER_ID') 
                ? '1412812195246859' 
                : $incomingId;

            Log::info("Message from {$senderPhone}: {$messageBody}");

            // Send template reply back for sandbox compatibility
            $this->sendWhatsAppMessage($senderPhone, $phoneNumberId);
        }

        return response()->json(['status' => 'success'], 200);
    }

    private function sendWhatsAppMessage($recipientPhone, $phoneNumberId)
    {
        // Sanitize recipient phone number (remove + or leading zeros for 254)
        $cleanPhone = preg_replace('/[^0-9]/', '', $recipientPhone);
        if (str_starts_with($cleanPhone, '2540')) {
            $cleanPhone = '254' . substr($cleanPhone, 4);
        }

        $accessToken = env('WHATSAPP_TOKEN');

        Log::info('Sending WhatsApp template message to sanitized number:', ['phone' => $cleanPhone]);

        // Using Meta's built-in sandbox-approved 'hello_world' template
        $response = Http::withToken($accessToken)
            ->post("https://graph.facebook.com/v21.0/{$phoneNumberId}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => $cleanPhone,
                'type' => 'template',
                'template' => [
                    'name' => 'hello_world',
                    'language' => [
                        'code' => 'en_US'
                    ]
                ],
            ]);

        Log::info('WhatsApp Outbound API Response:', $response->json());
    }
}
<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppController extends Controller
{
    /**
     * Meta GET verification handshake
     */
    public function verify(Request $request)
    {
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        $expectedVerifyToken = env('META_WA_VERIFY_TOKEN');

        if ($mode === 'subscribe' && $token === $expectedVerifyToken) {
            Log::info('Meta WhatsApp Webhook verified successfully!');
            return response($challenge, 200);
        }

        Log::warning('Meta WhatsApp Webhook verification failed.');
        return response('Forbidden', 403);
    }

    /**
     * Meta POST incoming message receiver
     */
    public function handleWebhook(Request $request)
    {
        $payload = $request->all();

        // Check if payload contains an incoming user message
        if (isset($payload['entry'][0]['changes'][0]['value']['messages'][0])) {
            $messageData = $payload['entry'][0]['changes'][0]['value']['messages'][0];
            $senderPhone = $messageData['from']; // e.g. 2547XXXXXXXX

            if (($messageData['type'] ?? '') === 'text') {
                $userMessage = $messageData['text']['body'];

                Log::info("WhatsApp text received from {$senderPhone}: {$userMessage}");

                // Echo reply test
                $replyText = " Hello! Migingo Guide server successfully received your message: \"{$userMessage}\"";
                $this->sendWhatsAppMessage($senderPhone, $replyText);
            }
        }

        // Meta requires a 200 OK within 20s
        return response()->json(['status' => 'success'], 200);
    }

    /**
     * Send outbound message back via Meta Graph API
     */
    private function sendWhatsAppMessage(string $recipientPhone, string $messageBody)
    {
        $phoneNumberId = env('META_WA_PHONE_NUMBER_ID');
        $accessToken = env('META_WA_TOKEN');

        $url = "https://graph.facebook.com/v18.0/{$phoneNumberId}/messages";

        $response = Http::withToken($accessToken)
            ->post($url, [
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                 => $recipientPhone,
                'type'               => 'text',
                'text'               => [
                    'preview_url' => false,
                    'body'        => $messageBody,
                ],
            ]);

        if ($response->failed()) {
            Log::error('Failed to send WhatsApp message via Meta API: ' . $response->body());
        }

        return $response->json();
    }
}
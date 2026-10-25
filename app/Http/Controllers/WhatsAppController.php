<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppWebhookController extends Controller
{
    // 1. Handles Meta's GET verification handshake
    public function verify(Request $request)
    {
        $verifyToken = 'migingo_guide_secret_token_123';

        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        if ($mode && $token) {
            if ($mode === 'subscribe' && $token === $verifyToken) {
                return response($challenge, 200)->header('Content-Type', 'text/plain');
            }
            return response('Verification failed', 403);
        }

        return response('Invalid request', 400);
    }

    // 2. Handles incoming WhatsApp POST messages and replies
    public function handle(Request $request)
    {
        Log::info('WhatsApp Webhook Payload:', $request->all());

        // Extract incoming data safely using Laravel data dot-notation
        $incomingMessage = $request->input('entry.0.changes.0.value.messages.0.text.body');
        $senderPhoneNumber = $request->input('entry.0.changes.0.value.messages.0.from');

        if ($incomingMessage && $senderPhoneNumber) {
            // Define your Meta credentials
            $phoneNumberId = '1412812195246859'; // Your test number ID from the dashboard
            $accessToken = 'EAAT7NTc9qDwBS1QMyw8dZBfDIrneixF5r5XmpVFJdbbFQoDCtp5i5jXXNjFyCq5mEZAoglsdYB8lZBRpmzN6DOVhrObrV1fTAh6Tw3ODav4bPkQ3OATawEsT88Dkkb4ygOd1ulfIVYDEKZBajM5hBgZBAPnROk9GnH4pEK8CfmFxnljdSuri6YpGVnxcZBauBfJ1sUDC1UDEwDzWlkHO6zetbFzL1WyaEBaxzySWTlvDCcMiOdQCAF0jZAOHl3MjdTZC8iC8xbMpAoHtnbyghq8ARwZDZD'; // Your temporary access token

            // Send a reply back via Meta Cloud API
            Http::withToken($accessToken)->post("https://graph.facebook.com/v25.0/{$phoneNumberId}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => $senderPhoneNumber,
                'type' => 'text',
                'text' => [
                    'body' => "Jambo! Welcome to Migingo Guide. You said: " . $incomingMessage
                ]
            ]);
        }

        // Always return a 200 OK quickly so Meta knows it was received
        return response()->json(['status' => 'success'], 200);
    }
}
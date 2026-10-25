<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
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

    // 2. Handles incoming WhatsApp POST messages
    public function handle(Request $request)
    {
        // Logs the payload to your storage/logs/laravel.log and terminal
        Log::info('WhatsApp Webhook Payload:', $request->all());

        // Always return a 200 OK quickly so Meta knows it was received
        return response()->json(['status' => 'success'], 200);
    }
}
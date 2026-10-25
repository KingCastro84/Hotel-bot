<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WhatsAppController extends Controller
{
    /**
     * Handle the WhatsApp Webhook Verification (GET request from Meta)
     */
    public function verifyWebhook(Request $request): Response
    {
        $verifyToken = 'migingo_guide_secret_token_123';

        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        // Check if mode and token match what's configured in Meta Dashboard
        if ($mode === 'subscribe' && $token === $verifyToken) {
            // Return the challenge string instantly with a 200 OK status
            return response($challenge, 200);
        }

        // If tokens don't match, return 403 Forbidden
        return response('Forbidden', 403);
    }

    /**
     * Handle incoming WhatsApp Messages & Events (POST request from Meta)
     */
    public function handleWebhook(Request $request)
    {
        // Log or handle incoming messages here later
        $data = $request->all();
        
        // Always return a 200 OK response quickly so Meta knows you received it
        return response()->json(['status' => 'success'], 200);
    }
}
<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Models\WhatsAppUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppController extends Controller
{
    /**
     * Handle Meta Webhook Verification (GET Handshake).
     */
    public function verifyWebhook(Request $request)
    {
        $verifyToken = env('WHATSAPP_VERIFY_TOKEN', 'migingo_secret_token');

        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        if ($mode && $token) {
            if ($mode === 'subscribe' && $token === $verifyToken) {
                return response($challenge, 200);
            }
            return response('Forbidden', 403);
        }

        return response('Bad Request', 400);
    }

    /**
     * Handle Incoming WhatsApp Webhook Messages (POST Request).
     */
    public function handleWebhook(Request $request)
    {
        $payload = $request->all();

        // 1. Extract message details safely from Meta payload
        $entry = $payload['entry'][0]['changes'][0]['value'] ?? null;

        if (!$entry || !isset($entry['messages'][0])) {
            return response()->json(['status' => 'ignored', 'reason' => 'No message found'], 200);
        }

        $messageData = $entry['messages'][0];
        $senderPhone = $messageData['from'] ?? null;
        $rawMessageBody = $messageData['text']['body'] ?? '';
        $profileName = $entry['contacts'][0]['profile']['name'] ?? 'Guest';

        if (!$senderPhone) {
            return response()->json(['status' => 'error', 'message' => 'Sender phone missing'], 400);
        }

        // Clean user input for command matching
        $cleanInput = strtolower(trim($rawMessageBody));

        Log::info("Message from {$senderPhone}: {$rawMessageBody}");

        // 2. Find or create user record in SQLite
        $user = WhatsAppUser::firstOrCreate(
            ['phone_number' => $senderPhone],
            [
                'name' => $profileName,
                'current_state' => 'WELCOME',
                'last_active_at' => now(),
            ]
        );

        $user->update(['last_active_at' => now()]);

        // 3. Save incoming message entry
        Message::create([
            'whats_app_user_id' => $user->id,
            'direction' => 'inbound',
            'body' => $rawMessageBody,
            'status' => 'received',
        ]);

        // 4. Process bot menu response logic
        $replyText = $this->generateBotReply($cleanInput, $profileName);

        // 5. Send reply via Meta WhatsApp Cloud API
        $apiResponse = $this->sendWhatsAppMessage($senderPhone, $replyText);

        // 6. Save outbound message record
        Message::create([
            'whats_app_user_id' => $user->id,
            'direction' => 'outbound',
            'body' => $replyText,
            'status' => isset($apiResponse['messages'][0]['id']) ? 'sent' : 'failed',
        ]);

        // Return instant feedback to Postman including the generated bot reply
        return response()->json([
            'status' => 'success',
            'incoming_message' => $rawMessageBody,
            'bot_reply' => $replyText,
            'meta_api_response' => $apiResponse,
        ], 200);
    }

    /**
     * Generate structured bot replies based on user input.
     */
    private function generateBotReply(string $input, string $name): string
    {
        switch ($input) {
            case 'menu':
            case 'hi':
            case 'hello':
            case 'start':
                return "👋 Hello {$name}! Welcome to *Migingo Guide*.\n\n" .
                    "Please select an option by replying with the corresponding number:\n\n" .
                    "1️⃣ View Local Attractions\n" .
                    "2️⃣ Recommended Hotels & Dining\n" .
                    "3️⃣ Transport & Travel Advice\n" .
                    "4️⃣ Contact Support\n\n" .
                    "Reply with *HELP* at any time.";

            case '1':
                return "📍 *Migingo Guide - Local Attractions*\n\n" .
                    "1. Migingo Island Cultural Tour\n" .
                    "2. Lake Victoria Boat Rides & Fishing\n" .
                    "3. Sunset View Points\n\n" .
                    "Reply *MENU* to return to the main menu.";

            case '2':
                return "🏨 *Migingo Guide - Dining & Lodging*\n\n" .
                    "1. Island Breeze Resort\n" .
                    "2. Fisherman's Haven Eatery\n" .
                    "3. Lake View Guest House\n\n" .
                    "Reply *MENU* to return to the main menu.";

            case '3':
                return "⛵ *Migingo Guide - Transport*\n\n" .
                    "Daily water taxi boats run between 7:00 AM and 6:00 PM.\n" .
                    "Ensure life jackets are worn during transit.\n\n" .
                    "Reply *MENU* to return to the main menu.";

            case '4':
            case 'help':
                return "📞 *Customer Support*\n\n" .
                    "For urgent inquiries, reach out directly at support@migingoguide.com or call +254 700 000 000.\n\n" .
                    "Reply *MENU* to start over.";

            default:
                return "Sorry, I didn't recognize that command. 🤔\n\n" .
                    "Please reply with *MENU* to see available choices.";
        }
    }

    /**
     * Send message request to Meta Graph API.
     */
    private function sendWhatsAppMessage(string $recipientPhone, string $messageText)
    {
        $token = env('WHATSAPP_TOKEN');
        $phoneId = env('WHATSAPP_PHONE_ID', '1412812195246859');

        if (!$token) {
            Log::error("WHATSAPP_TOKEN is not set in .env file.");
            return ['error' => 'Missing token'];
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

        return $responseData;
    }
}
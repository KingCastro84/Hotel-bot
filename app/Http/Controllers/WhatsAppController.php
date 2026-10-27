<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Models\WhatsAppUser;
use App\Models\Attraction;
use App\Models\Hotel;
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

        // 2. Find or update user record in SQLite
        $user = WhatsAppUser::firstOrCreate(
            ['phone_number' => $senderPhone],
            [
                'name' => $profileName,
                'current_state' => 'MAIN_MENU',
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

        // 4. Process bot menu response logic with dynamic state tracking
        $replyText = $this->generateBotReply($user, $cleanInput, $profileName);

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
            'current_state' => $user->fresh()->current_state,
            'bot_reply' => $replyText,
            'meta_api_response' => $apiResponse,
        ], 200);
    }

    /**
     * Generate structured bot replies dynamically from database records.
     */
    private function generateBotReply(WhatsAppUser $user, string $input, string $name): string
    {
        // Global override: Typing 'menu', 'start', or '0' resets the user back to MAIN_MENU
        if (in_array($input, ['menu', 'hi', 'hello', 'start', '0'])) {
            $user->update(['current_state' => 'MAIN_MENU']);
            return "👋 Hello {$name}! Welcome to *Migingo Guide*.\n\n" .
                "Please select an option by replying with the number:\n\n" .
                "1️⃣ Local Attractions\n" .
                "2️⃣ Hotels & Dining\n" .
                "3️⃣ Transport & Travel Advice\n" .
                "4️⃣ Contact Support\n\n" .
                "Reply with *HELP* at any time.";
        }

        // Evaluate response based on user's current conversation state
        switch ($user->current_state) {

            case 'MAIN_MENU':
                switch ($input) {
                    case '1':
                        $user->update(['current_state' => 'VIEWING_ATTRACTIONS']);
                        $attractions = Attraction::all();
                        
                        if ($attractions->isEmpty()) {
                            return "📍 *Migingo Guide - Local Attractions*\n\nNo attractions available at the moment.\n\nReply *MENU* to return.";
                        }

                        $response = "📍 *Migingo Guide - Local attractions*\n\nSelect an item to read more:\n";
                        foreach ($attractions as $index => $attraction) {
                            $num = $index + 1;
                            $response .= "{$num}️⃣ {$attraction->name}\n";
                        }
                        $response .= "\nReply *0* or *MENU* to return to the main menu.";
                        return $response;

                    case '2':
                        $user->update(['current_state' => 'VIEWING_HOTELS']);
                        $hotels = Hotel::all();

                        if ($hotels->isEmpty()) {
                            return "🏨 *Migingo Guide - Hotels & Dining*\n\nNo hotels available at the moment.\n\nReply *MENU* to return.";
                        }

                        $response = "🏨 *Migingo Guide - Hotels & Dining*\n\nSelect an establishment to view details:\n";
                        foreach ($hotels as $index => $hotel) {
                            $num = $index + 1;
                            $response .= "{$num}️⃣ {$hotel->name}\n";
                        }
                        $response .= "\nReply *0* or *MENU* to return to the main menu.";
                        return $response;

                    case '3':
                        return "⛵ *Migingo Guide - Transport*\n\n" .
                            "Daily water taxi boats run between 7:00 AM and 6:00 PM.\n" .
                            "Ensure life jackets are worn during transit.\n\n" .
                            "Reply *0* or *MENU* to return to the main menu.";

                    case '4':
                    case 'help':
                        return "📞 *Customer Support*\n\n" .
                            "Reach out directly at support@migingoguide.com or call +254 700 000 000.\n\n" .
                            "Reply *0* or *MENU* to return to main menu.";

                    default:
                        return "Option not recognized. Please reply with 1, 2, 3, or 4, or send *MENU*.";
                }

            case 'VIEWING_ATTRACTIONS':
                $attractions = Attraction::all();
                $selectedIndex = (int)$input - 1;

                if (isset($attractions[$selectedIndex])) {
                    $att = $attractions[$selectedIndex];
                    return "🏝️ *{$att->name}*\n\n" .
                        "{$att->description}\n\n" .
                        ($att->details ? "Details: {$att->details}\n\n" : "") .
                        "Reply *MENU* to return to main menu.";
                }
                return "Invalid selection. Reply with a valid number from the list, or *MENU* to go back.";

            case 'VIEWING_HOTELS':
                $hotels = Hotel::all();
                $selectedIndex = (int)$input - 1;

                if (isset($hotels[$selectedIndex])) {
                    $hotel = $hotels[$selectedIndex];
                    return "🌅 *{$hotel->name}*\n\n" .
                        "{$hotel->description}\n\n" .
                        "Rates: {$hotel->rate}\n\n" .
                        "Reply *MENU* to return to main menu.";
                }
                return "Invalid selection. Reply with a valid number from the list, or *MENU* to go back.";

            default:
                $user->update(['current_state' => 'MAIN_MENU']);
                return "Session reset. Please reply with *MENU* to view choices.";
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
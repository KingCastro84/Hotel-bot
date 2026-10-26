<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Models\WhatsAppUser;
use App\Services\WhatsAppBotService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class WhatsAppController extends Controller
{
    protected WhatsAppBotService $botService;

    public function __construct(WhatsAppBotService $botService)
    {
        $this->botService = $botService;
    }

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
            $profileName = $value['contacts'][0]['profile']['name'] ?? 'User';

            // Automatically use your Phone Number ID (with fallback protection)
            $incomingId = $value['metadata']['phone_number_id'] ?? '';
            $phoneNumberId = (empty($incomingId) || $incomingId === 'YOUR_META_PHONE_NUMBER_ID') 
                ? '1412812195246859' 
                : $incomingId;

            Log::info("Message from {$senderPhone}: {$messageBody}");

            // 1. Find or create user record in SQLite
            $user = WhatsAppUser::firstOrCreate(
                ['phone_number' => $senderPhone],
                [
                    'name' => $profileName,
                    'current_state' => 'WELCOME',
                    'last_active_at' => now(),
                ]
            );

            $user->update(['last_active_at' => now()]);

            // 2. Save incoming message entry
            Message::create([
                'whats_app_user_id' => $user->id,
                'direction' => 'inbound',
                'body' => $messageBody,
                'status' => 'received',
            ]);

            // 3. Delegate message to WhatsAppBotService to handle restaurant logic & replies
            $this->botService->handleIncomingMessage($user, $messageBody, $phoneNumberId);
        }

        return response()->json(['status' => 'success'], 200);
    }
}
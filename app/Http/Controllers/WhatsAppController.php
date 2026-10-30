<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Models\WhatsAppUser;
use App\Services\ConversationService;
use App\Services\StaffConsoleService;
use App\Services\StaffNotifier;
use App\Services\WhatsAppCloudService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Talks to Meta only: verification, parsing, duplicate protection, logging, sending.
 * The conversation itself lives in ConversationService.
 */
class WhatsAppController extends Controller
{
    /** After this many idle hours the next message restarts at the main menu (the cart is kept). */
    private const SESSION_TIMEOUT_HOURS = 6;

    public function __construct(
        private WhatsAppCloudService $whatsApp,
        private ConversationService $conversation,
        private StaffNotifier $staff,
        private StaffConsoleService $console,
    ) {
    }

    /**
     * Meta webhook verification (GET handshake).
     */
    public function verifyWebhook(Request $request)
    {
        // PHP turns "hub.mode" into "hub_mode"; accept both spellings.
        $mode      = $request->query('hub_mode', $request->query('hub.mode'));
        $token     = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));

        if ($mode === null || $token === null) {
            return response('Bad Request', 400);
        }

        $expected = (string) config('services.whatsapp.verify_token');

        if ($expected !== ''
            && $mode === 'subscribe'
            && hash_equals($expected, (string) $token)) {
            return response((string) $challenge, 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /**
     * Incoming WhatsApp messages (POST).
     * Answers 200 for anything that is not a genuine error, otherwise Meta keeps retrying.
     */
    public function handleWebhook(Request $request): JsonResponse
    {
        $value   = $request->input('entry.0.changes.0.value');
        $message = is_array($value) ? ($value['messages'][0] ?? null) : null;

        // Delivery and read receipts arrive here too; they carry no "messages" key.
        if (! $message) {
            return response()->json(['status' => 'ignored', 'reason' => 'No message found']);
        }

        $senderPhone = $message['from'] ?? null;
        $waMessageId = $message['id'] ?? null;

        if (! $senderPhone) {
            Log::warning('WhatsApp webhook message without sender');

            return response()->json(['status' => 'ignored', 'reason' => 'Sender phone missing']);
        }

        // Meta retries deliveries; never process the same message twice.
        if ($waMessageId && Message::where('wamid', $waMessageId)->exists()) {
            return response()->json(['status' => 'duplicate']);
        }

        $rawBody      = $this->extractText($message);
        $incomingName = $value['contacts'][0]['profile']['name'] ?? null;

        $user = WhatsAppUser::firstOrCreate(
            ['phone_number' => $senderPhone],
            [
                'name'           => $incomingName ?? 'Guest',
                'current_state'  => ConversationService::STATE_MAIN_MENU,
                'last_active_at' => now(),
            ]
        );

        $isFirstContact = $user->wasRecentlyCreated;

        $sessionExpired = ! $isFirstContact
            && $user->last_active_at !== null
            && Carbon::parse($user->last_active_at)->lt(now()->subHours(self::SESSION_TIMEOUT_HOURS));

        $user->update(array_filter([
            'name'           => $incomingName,
            'last_active_at' => now(),
        ]));

        try {
            Message::create([
                'whats_app_user_id' => $user->id,
                'wamid'             => $waMessageId,
                'direction'         => 'inbound',
                'body'              => $rawBody,
                'status'            => 'received',
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['status' => 'duplicate']);
        }

        if (str_starts_with($rawBody, '!') && $this->staff->isStaff($senderPhone)) {
            // Staff console: only numbers listed in RESTAURANT_STAFF_NUMBERS, only messages starting with "!".
            $replyText = $this->console->handle($user, $rawBody);
        } elseif ($isFirstContact || $sessionExpired) {
            // First contact or a long pause: always start at the main menu.
            $replyText = $this->conversation->showMainMenu($user);
        } elseif ($rawBody === '') {
            $replyText = "Sorry, I can only read text messages at the moment.\n\nReply MENU to see the options.";
        } else {
            $replyText = $this->conversation->handle($user, $rawBody);
        }

        $outboundId = $this->whatsApp->sendText($senderPhone, $replyText);

        Message::create([
            'whats_app_user_id' => $user->id,
            'wamid'             => $outboundId,
            'direction'         => 'outbound',
            'body'              => $replyText,
            'status'            => ! $this->whatsApp->isEnabled() ? 'not_sent' : ($outboundId ? 'sent' : 'failed'),
        ]);

        return response()->json([
            'status'           => 'success',
            'incoming_message' => $rawBody,
            'current_state'    => $user->fresh()->current_state,
            'bot_reply'        => $replyText,
            'wa_message_id'    => $outboundId,
            'send_enabled'     => $this->whatsApp->isEnabled(),
        ]);
    }

    /**
     * Pull usable text out of the different Meta message types.
     * Interactive replies return the button or list row id.
     */
    private function extractText(array $message): string
    {
        return trim((string) match ($message['type'] ?? '') {
            'text'        => $message['text']['body'] ?? '',
            'interactive' => $message['interactive']['button_reply']['id']
                ?? $message['interactive']['list_reply']['id']
                ?? '',
            'button'      => $message['button']['text'] ?? '',
            default       => '',
        });
    }
}

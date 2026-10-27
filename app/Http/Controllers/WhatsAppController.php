<?php

namespace App\Http\Controllers;

use App\Models\Attraction;
use App\Models\Hotel;
use App\Models\Message;
use App\Models\WhatsAppUser;
use App\Services\WhatsAppCloudService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class WhatsAppController extends Controller
{
    private const STATE_MAIN_MENU   = 'MAIN_MENU';
    private const STATE_ATTRACTIONS = 'VIEWING_ATTRACTIONS';
    private const STATE_HOTELS      = 'VIEWING_HOTELS';

    /** Typing any of these resets the user to the main menu from any state. */
    private const RESET_COMMANDS = ['menu', 'hi', 'hello', 'hey', 'start', '0'];

    /** After this many idle hours the next message restarts at the main menu. */
    private const SESSION_TIMEOUT_HOURS = 6;

    public function __construct(private WhatsAppCloudService $whatsApp)
    {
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
     * Always answers 200 for anything that is not a genuine error, otherwise Meta keeps retrying.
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
            Log::warning('WhatsApp webhook message without sender', ['message' => $message]);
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
                'current_state'  => self::STATE_MAIN_MENU,
                'last_active_at' => now(),
            ]
        );

        $sessionExpired = $user->last_active_at !== null
            && Carbon::parse($user->last_active_at)->lt(now()->subHours(self::SESSION_TIMEOUT_HOURS));

        $user->update(array_filter([
            'name'           => $incomingName,
            'last_active_at' => now(),
        ]));

        $displayName = $user->name ?: 'Guest';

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

        // First contact or a long pause: always show the menu, whatever the user typed.
        if ($user->wasRecentlyCreated || $sessionExpired) {
            $user->update(['current_state' => self::STATE_MAIN_MENU]);
            $replyText = $this->mainMenuText($displayName);
        } elseif ($rawBody === '') {
            $replyText = $this->lines([
                'Sorry, I can only read text messages at the moment.',
                '',
                'Reply *MENU* to see the options.',
            ]);
        } else {
            $replyText = $this->generateBotReply($user, $this->normalizeInput($rawBody), $displayName);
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

    /* ------------------------------------------------------------------ */
    /* Input handling                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Pull usable text out of the different Meta message types.
     * Interactive replies (Phase 5) return the button or list row id.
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

    /**
     * Lowercase, strip punctuation so "Hi!" and "menu." still match commands.
     */
    private function normalizeInput(string $raw): string
    {
        $clean = mb_strtolower(trim($raw));
        $clean = preg_replace('/[^\p{L}\p{N}\s_]/u', '', $clean) ?? $clean;
        $clean = preg_replace('/\s+/', ' ', $clean) ?? $clean;

        return trim($clean);
    }

    /* ------------------------------------------------------------------ */
    /* State machine                                                       */
    /* ------------------------------------------------------------------ */

    private function generateBotReply(WhatsAppUser $user, string $input, string $name): string
    {
        // Global overrides work from every state.
        if (in_array($input, self::RESET_COMMANDS, true)) {
            $user->update(['current_state' => self::STATE_MAIN_MENU]);
            return $this->mainMenuText($name);
        }

        if ($input === 'help') {
            return $this->supportText();
        }

        return match ($user->current_state) {
            self::STATE_MAIN_MENU   => $this->handleMainMenu($user, $input),
            self::STATE_ATTRACTIONS => $this->handleAttractions($input),
            self::STATE_HOTELS      => $this->handleHotels($input),
            default                 => $this->resetSession($user, $name),
        };
    }

    private function handleMainMenu(WhatsAppUser $user, string $input): string
    {
        switch ($input) {
            case '1':
                $user->update(['current_state' => self::STATE_ATTRACTIONS]);
                return $this->attractionsListText();

            case '2':
                $user->update(['current_state' => self::STATE_HOTELS]);
                return $this->hotelsListText();

            case '3':
                return $this->lines([
                    '*Migingo Guide - Transport*',
                    '',
                    'Daily water taxi boats run between 7:00 AM and 6:00 PM.',
                    'Ensure life jackets are worn during transit.',
                    '',
                    'Reply *0* or *MENU* to return to the main menu.',
                ]);

            case '4':
                return $this->supportText();

            default:
                return 'Option not recognized. Please reply with 1, 2, 3 or 4, or send *MENU*.';
        }
    }

    private function handleAttractions(string $input): string
    {
        $attraction = $this->pickByNumber($this->attractions(), $input);

        if (! $attraction) {
            return $this->lines([
                'Invalid selection. Reply with a number from the list, or *MENU* to go back.',
                '',
                $this->attractionsListText(),
            ]);
        }

        return $this->lines(array_filter([
            "*{$attraction->name}*",
            '',
            $attraction->description,
            '',
            $attraction->details ? "Details: {$attraction->details}" : null,
            $attraction->details ? '' : null,
            'Reply with another number to read about a different attraction, or *MENU* to return.',
        ], fn ($line) => $line !== null));
    }

    private function handleHotels(string $input): string
    {
        $hotel = $this->pickByNumber($this->hotels(), $input);

        if (! $hotel) {
            return $this->lines([
                'Invalid selection. Reply with a number from the list, or *MENU* to go back.',
                '',
                $this->hotelsListText(),
            ]);
        }

        $lines = ["*{$hotel->name}*", '', $hotel->description, ''];

        if ($hotel->rate) {
            $lines[] = "Rates: {$hotel->rate}";
        }

        if ($hotel->hours) {
            $lines[] = "Open: {$hotel->hours}";
        }

        if ($hotel->rate || $hotel->hours) {
            $lines[] = '';
        }

        $lines[] = 'Reply with another number to view a different establishment, or *MENU* to return.';

        return $this->lines($lines);
    }

    /** Covers legacy or unknown states such as the table default 'WELCOME'. */
    private function resetSession(WhatsAppUser $user, string $name): string
    {
        $user->update(['current_state' => self::STATE_MAIN_MENU]);

        return $this->mainMenuText($name);
    }

    /* ------------------------------------------------------------------ */
    /* Content builders                                                    */
    /* ------------------------------------------------------------------ */

    private function mainMenuText(string $name): string
    {
        return $this->lines([
            "Hello {$name}! Welcome to *Migingo Guide*.",
            '',
            'Please select an option by replying with the number:',
            '',
            '1. Local Attractions',
            '2. Hotels & Dining',
            '3. Transport & Travel Advice',
            '4. Contact Support',
            '',
            'Reply with *HELP* at any time.',
        ]);
    }

    private function supportText(): string
    {
        return $this->lines([
            '*Customer Support*',
            '',
            'Reach out directly at support@migingoguide.com or call +254 700 000 000.',
            '',
            'Reply *0* or *MENU* to return to the main menu.',
        ]);
    }

    private function attractionsListText(): string
    {
        $items = $this->attractions();

        if ($items->isEmpty()) {
            return "*Migingo Guide - Local Attractions*\n\nNo attractions available at the moment.\n\nReply *MENU* to return.";
        }

        return $this->numberedList('*Migingo Guide - Local Attractions*', 'Select an item to read more:', $items);
    }

    private function hotelsListText(): string
    {
        $items = $this->hotels();

        if ($items->isEmpty()) {
            return "*Migingo Guide - Hotels & Dining*\n\nNo hotels available at the moment.\n\nReply *MENU* to return.";
        }

        return $this->numberedList('*Migingo Guide - Hotels & Dining*', 'Select an establishment to view details:', $items);
    }

    private function numberedList(string $title, string $prompt, Collection $items): string
    {
        $lines = [$title, '', $prompt];

        foreach ($items->values() as $index => $item) {
            $lines[] = ($index + 1) . ". {$item->name}";
        }

        $lines[] = '';
        $lines[] = 'Reply *0* or *MENU* to return to the main menu.';

        return $this->lines($lines);
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    /** Stable ordering so a number always points to the same record. */
    private function attractions(): Collection
    {
        return Attraction::orderBy('id')->get();
    }

    private function hotels(): Collection
    {
        return Hotel::orderBy('id')->get();
    }

    /** Returns the item for "1", "2", ... or null for anything that is not a valid list number. */
    private function pickByNumber(Collection $items, string $input): ?Model
    {
        if (! ctype_digit($input)) {
            return null;
        }

        $number = (int) $input;

        return $number >= 1 ? $items->values()->get($number - 1) : null;
    }

    private function lines(array $lines): string
    {
        return implode("\n", $lines);
    }
}
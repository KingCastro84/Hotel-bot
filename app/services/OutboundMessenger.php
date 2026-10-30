<?php

namespace App\Services;

use App\Models\Message;
use App\Models\WhatsAppUser;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a free-form WhatsApp message to a known customer or staff member and logs it.
 * WhatsApp only allows free-form messages within 24 hours of the person's last message
 * to us; outside that window an approved template is needed (a later phase).
 */
class OutboundMessenger
{
    public function __construct(private WhatsAppCloudService $whatsApp)
    {
    }

    public function windowOpen(WhatsAppUser $user): bool
    {
        return $user->last_active_at !== null && $user->last_active_at->gt(now()->subHours(24));
    }

    /**
     * @return string sent | failed | not_sent (sending switched off) | outside_window
     */
    public function sendToUser(WhatsAppUser $user, string $text): string
    {
        if (! $this->windowOpen($user)) {
            return 'outside_window';
        }

        $id = null;

        try {
            $id = $this->whatsApp->sendText($user->phone_number, $text);
        } catch (Throwable $e) {
            Log::error('WhatsApp send threw: ' . $e->getMessage());
        }

        $status = ! $this->whatsApp->isEnabled() ? 'not_sent' : ($id ? 'sent' : 'failed');

        Message::create([
            'whats_app_user_id' => $user->id,
            'wamid'             => $id,
            'direction'         => 'outbound',
            'body'              => $text,
            'status'            => $status,
        ]);

        return $status;
    }
}

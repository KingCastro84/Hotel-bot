<?php

namespace App\Services;

use App\Models\WhatsAppUser;
use App\Models\Message;
use App\Models\MenuItem;
use App\Models\CustomerCredit;
use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppBotService
{
    public function handleIncomingMessage(WhatsAppUser $user, string $messageBody, string $phoneNumberId)
    {
        $text = trim(strtolower($messageBody));
        
        // 1. Check if user has outstanding debt and gently remind them if they interact
        $credit = CustomerCredit::where('whats_app_user_id', $user->id)->first();
        $debtNotice = "";
        if ($credit && $credit->outstanding_balance > 0) {
            $debtNotice = "⚠️ *Account Notice*: You have an active balance of *KES {$credit->outstanding_balance}*. Kindly clear via M-Pesa when placing your next order. 🙏\n\n";
        }

        // Switch based on user input or state
        if (in_array($text, ['hi', 'hello', 'menu', '0'])) {
            $user->update(['current_state' => 'MAIN_MENU']);
            $menuItems = MenuItem::where('is_available', true)->get();
            
            $replyText = "Karibu to *Migingo Guide & Restaurant* 🏝️🍽️!\n\n" . $debtNotice . "Choose an option:\n";
            foreach ($menuItems as $index => $item) {
                $badge = $item->is_new ? " 🔥 [NEW]" : "";
                $replyText .= ($index + 1) . ". {$item->name} - KES {$item->price}{$badge}\n";
            }
            $replyText .= "\n💡 *Tip*: Reply with the *item number* to order, *'recommend'* for suggestions, or *'balance'* to check your account.";

            $this->sendTextMessage($user, $phoneNumberId, $replyText);

        } elseif ($text === 'balance') {
            $balance = $credit ? $credit->outstanding_balance : 0.00;
            $this->sendTextMessage($user, $phoneNumberId, "💳 *Your Financial Record*:\nOutstanding Debt: *KES {$balance}*\n\nYou can clear your balance via M-Pesa Till: 543210 (Migingo Dining).");

        } elseif ($text === 'recommend') {
            // Smart Recommendation based on user's past order memory
            $lastOrder = Order::where('whats_app_user_id', $user->id)->latest()->first();
            $recommendation = "";
            
            if ($lastOrder) {
                $recommendation = "Based on your previous orders, we think you'll love our *Ugali na Nyama Choma* or our new *Kuku Wetu Fry* today! 🍗";
            } else {
                $recommendation = "Since it's your first time, our most popular dish is the *Beef Pilau na Kachumbari* (KES 350)! 🍛";
            }
            
            $this->sendTextMessage($user, $phoneNumberId, "🧠 *Smart Recommendation for You*:\n{$recommendation}\n\nReply with the meal name or number to order!");

        } else {
            // Check if user selected a menu number
            $menuItems = MenuItem::where('is_available', true)->get();
            $selectedIndex = (int)$text - 1;

            if (isset($menuItems[$selectedIndex])) {
                $selectedItem = $menuItems[$selectedIndex];
                
                // Create an order
                $order = Order::create([
                    'whats_app_user_id' => $user->id,
                    'order_summary' => $selectedItem->name,
                    'total_amount' => $selectedItem->price,
                    'payment_status' => 'paid',
                    'status' => 'preparing'
                ]);

                $replyText = "✅ *Order Confirmed!*\n\n"
                    . "You ordered: *{$selectedItem->name}*\n"
                    . "Total: *KES {$selectedItem->price}*\n\n"
                    . "Your meal is being prepared fresh! Type *MENU* to order more.";

                $this->sendTextMessage($user, $phoneNumberId, $replyText);
            } else {
                $this->sendTextMessage($user, $phoneNumberId, "I didn't catch that. Type *MENU* to view our Kenyan meals or *'recommend'* for suggestions.");
            }
        }
    }

    private function sendTextMessage(WhatsAppUser $user, string $phoneNumberId, string $text)
    {
        $cleanPhone = preg_replace('/[^0-9]/', '', $user->phone_number);
        $accessToken = env('WHATSAPP_TOKEN');

        $response = Http::withToken($accessToken)
            ->post("https://graph.facebook.com/v21.0/{$phoneNumberId}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => $cleanPhone,
                'type' => 'text',
                'text' => ['body' => $text],
            ]);

        $responseData = $response->json();
        Log::info('Restaurant Bot Outbound Response:', $responseData);

        $wamid = $responseData['messages'][0]['id'] ?? null;

        Message::create([
            'whats_app_user_id' => $user->id,
            'direction' => 'outbound',
            'body' => $text,
            'wamid' => $wamid,
            'status' => 'sent',
        ]);
    }
}
<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\WhatsAppUser;
use App\Models\MenuItem;
use Illuminate\Support\Facades\Http;

class BroadcastNewMeal extends Command
{
    protected $signature = 'whatsapp:broadcast-new-meal';
    protected $description = 'Broadcasts newly introduced restaurant meals to all registered WhatsApp users';

    public function handle()
    {
        $newMeal = MenuItem::where('is_new', true)->first();
        if (!$newMeal) {
            $this->info('No new meals marked for broadcast.');
            return;
        }

        $users = WhatsAppUser::all();
        $accessToken = env('WHATSAPP_TOKEN');
        $phoneNumberId = '1412812195246859'; // Your Meta Phone ID

        $message = "🔥 *New Meal Alert at Migingo Guide!* 🔥\n\n"
            . "We have just added *{$newMeal->name}* to our menu!\n\n"
            . "📝 *Description*: {$newMeal->description}\n"
            . "💰 *Price*: KES {$newMeal->price}\n\n"
            . "Reply *MENU* right now to place your order!";

        foreach ($users as $user) {
            $cleanPhone = preg_replace('/[^0-9]/', '', $user->phone_number);
            
            Http::withToken($accessToken)
                ->post("https://graph.facebook.com/v21.0/{$phoneNumberId}/messages", [
                    'messaging_product' => 'whatsapp',
                    'to' => $cleanPhone,
                    'type' => 'text',
                    'text' => ['body' => $message],
                ]);
        }

        $this->info('New meal broadcast sent to all users successfully!');
    }
}
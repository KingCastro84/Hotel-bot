<?php

namespace App\Console\Commands;

use App\Models\MenuItem;
use App\Models\WhatsAppUser;
use App\Services\WhatsAppCloudService;
use App\Support\Money;
use Illuminate\Console\Command;

/**
 * Tell customers about a meal marked is_new.
 *
 * WhatsApp only allows free-form messages to customers who wrote to you in the
 * last 24 hours, so only those customers (who have not opted out) are messaged.
 * Reaching everyone else needs a Meta-approved message template (a later phase).
 */
class BroadcastNewMeal extends Command
{
    protected $signature = 'whatsapp:broadcast-new-meal {--dry-run : Show who would receive the message without sending anything}';

    protected $description = 'Announce the newest meal marked as new to customers who are active in the last 24 hours';

    public function handle(WhatsAppCloudService $whatsApp): int
    {
        $meal = MenuItem::available()->where('is_new', true)->latest('id')->first();

        if (! $meal) {
            $this->info('No new meals marked for broadcast.');

            return self::SUCCESS;
        }

        $optedIn    = WhatsAppUser::where('marketing_opt_in', true);
        $recipients = (clone $optedIn)->where('last_active_at', '>=', now()->subHours(24))->get();
        $skipped    = (clone $optedIn)->count() - $recipients->count();

        $message = implode("\n", [
            '*New on the menu at ' . config('restaurant.name') . '!*',
            '',
            "We have just added *{$meal->name}*.",
            (string) $meal->description,
            'Price: ' . Money::format((int) $meal->price),
            '',
            'Reply BROWSE to order now.',
        ]);

        $this->info("Meal: {$meal->name}");
        $this->info('Recipients: ' . $recipients->count());
        $this->info("Skipped (not active in the last 24 hours): {$skipped}");

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was sent.');

            return self::SUCCESS;
        }

        $sent = 0;

        foreach ($recipients as $user) {
            if ($whatsApp->sendText($user->phone_number, $message) !== null) {
                $sent++;
            }
        }

        $this->info("Sent: {$sent}");

        return self::SUCCESS;
    }
}

<?php

namespace Tests\Feature;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\WhatsAppUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BroadcastNewMealTest extends TestCase
{
    use RefreshDatabase;

    private function customer(string $phone, array $extra = []): WhatsAppUser
    {
        return WhatsAppUser::create(array_merge([
            'phone_number'     => $phone,
            'name'             => 'Customer',
            'current_state'    => 'MAIN_MENU',
            'last_active_at'   => now()->subHours(2),
            'marketing_opt_in' => true,
        ], $extra));
    }

    private function newMeal(): MenuItem
    {
        $category = MenuCategory::create(['name' => 'Main Meals', 'sort_order' => 1]);

        return MenuItem::create([
            'menu_category_id' => $category->id,
            'name'             => 'Kuku Wetu Fry na Ugali',
            'price'            => 550,
            'is_new'           => true,
        ]);
    }

    public function test_nothing_is_sent_when_no_meal_is_marked_new(): void
    {
        $this->artisan('whatsapp:broadcast-new-meal', ['--dry-run' => true])
            ->expectsOutputToContain('No new meals marked for broadcast.')
            ->assertExitCode(0);
    }

    public function test_only_recent_opted_in_customers_are_recipients(): void
    {
        $this->newMeal();

        $this->customer('254700000001');                                              // eligible
        $this->customer('254700000002', ['last_active_at' => now()->subDays(3)]);     // outside the 24-hour window
        $this->customer('254700000003', ['marketing_opt_in' => false]);               // opted out

        $this->artisan('whatsapp:broadcast-new-meal', ['--dry-run' => true])
            ->expectsOutputToContain('Recipients: 1')
            ->expectsOutputToContain('Skipped (not active in the last 24 hours): 1')
            ->expectsOutputToContain('Dry run: nothing was sent.')
            ->assertExitCode(0);
    }
}

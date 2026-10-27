<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Attraction;
use App\Models\Hotel;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        Attraction::create([
            'name' => 'Migingo Island Cultural Tour',
            'description' => 'Experience the rich heritage and community life.',
            'details' => 'Guided walking tours available daily.'
        ]);

        Attraction::create([
            'name' => 'Lake Victoria Fishing Excursion',
            'description' => 'Half-day boat trips targeting Nile Perch and Tilapia.',
            'details' => 'Includes gear and local guide.'
        ]);

        Hotel::create([
            'name' => 'Island Breeze Resort',
            'description' => 'Comfortable rooms with lake views and private dining.',
            'rate' => '$45/night'
        ]);

        Hotel::create([
            'name' => "Fisherman's Haven Eatery",
            'description' => 'Famous for fresh Lake Victoria tilapia and local delicacies.',
            'rate' => 'Open 8 AM - 10 PM'
        ]);
    }
}
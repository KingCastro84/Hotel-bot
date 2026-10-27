<?php

namespace Database\Seeders;

use App\Models\Attraction;
use App\Models\Hotel;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     * Safe to run repeatedly: records are matched by name and updated, never duplicated.
     */
    public function run(): void
    {
        $attractions = [
            [
                'name'        => 'Migingo Island Cultural Tour',
                'description' => 'Experience the rich heritage and community life.',
                'details'     => 'Guided walking tours available daily.',
            ],
            [
                'name'        => 'Lake Victoria Fishing Excursion',
                'description' => 'Half-day boat trips targeting Nile Perch and Tilapia.',
                'details'     => 'Includes gear and local guide.',
            ],
        ];

        foreach ($attractions as $attraction) {
            Attraction::updateOrCreate(['name' => $attraction['name']], $attraction);
        }

        $hotels = [
            [
                'name'        => 'Island Breeze Resort',
                'description' => 'Comfortable rooms with lake views and private dining.',
                'rate'        => '$45/night',
                'hours'       => null,
            ],
            [
                'name'        => "Fisherman's Haven Eatery",
                'description' => 'Famous for fresh Lake Victoria tilapia and local delicacies.',
                'rate'        => null,
                'hours'       => '8 AM - 10 PM daily',
            ],
        ];

        foreach ($hotels as $hotel) {
            Hotel::updateOrCreate(['name' => $hotel['name']], $hotel);
        }
    }
}
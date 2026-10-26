<?php

namespace Database\Seeders;

use App\Models\MenuItem;
use Illuminate\Database\Seeder;

class MenuItemSeeder extends Seeder
{
    public function run(): void
    {
        $meals = [
            ['name' => 'Ugali na Nyama Choma (Mbuzi)', 'description' => 'Classic firm ugali served with juicy roasted goat meat and kachumbari.', 'price' => 450.00, 'category' => 'main', 'is_new' => false],
            ['name' => 'Ugali Sukuma na Tilapia', 'description' => 'Whole fried Tilapia fish from Lake Victoria, served with ugali and sukuma wiki.', 'price' => 500.00, 'category' => 'main', 'is_new' => false],
            ['name' => 'Beef Pilau na Kachumbari', 'description' => 'Aromatic spiced rice cooked with tender beef chunks, served with fresh kachumbari.', 'price' => 350.00, 'category' => 'main', 'is_new' => false],
            ['name' => 'Chapati na Ndengu', 'description' => 'Two soft layered chapatis served with rich, flavorful green grams (ndengu).', 'price' => 200.00, 'category' => 'main', 'is_new' => false],
            ['name' => 'Kuku Wetu Fry na Ugali', 'description' => 'Traditional wet-fry chicken stew served hot with maize ugali.', 'price' => 550.00, 'category' => 'main', 'is_new' => true], // Highlighted as a new meal!
            ['name' => 'African Chai na Mandazi', 'description' => 'Spiced Kenyan milk tea served with 2 golden brown mandazis.', 'price' => 100.00, 'category' => 'snack', 'is_new' => false],
        ];

        foreach ($meals as $meal) {
            MenuItem::updateOrCreate(['name' => $meal['name']], $meal);
        }
    }
}
<?php

namespace Database\Seeders;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use Illuminate\Database\Seeder;

/**
 * Menu data. Safe to run repeatedly: records are matched by name and updated.
 * Prices are whole Kenya shillings. Set the last value to true to feature a meal
 * as new (shown with a [NEW] tag and used by: php artisan whatsapp:broadcast-new-meal).
 */
class MenuSeeder extends Seeder
{
    public function run(): void
    {
        $menu = [
            'Main Meals' => [
                ['Ugali na Nyama Choma (Mbuzi)', 'Classic firm ugali served with juicy roasted goat meat and kachumbari.', 450, ['lunch', 'dinner'], false],
                ['Ugali Sukuma na Tilapia', 'Whole fried Tilapia fish from Lake Victoria, served with ugali and sukuma wiki.', 500, ['lunch', 'dinner'], false],
                ['Beef Pilau na Kachumbari', 'Aromatic spiced rice cooked with tender beef chunks, served with fresh kachumbari.', 350, ['lunch', 'dinner'], false],
                ['Chapati na Ndengu', 'Two soft layered chapatis served with rich, flavorful green grams (ndengu).', 200, ['vegetarian', 'breakfast', 'lunch'], false],
                ['Kuku Wetu Fry na Ugali', 'Traditional wet-fry chicken stew served hot with maize ugali.', 550, ['lunch', 'dinner'], true],
            ],
            'Snacks' => [
                ['African Chai na Mandazi', 'Spiced Kenyan milk tea served with 2 golden brown mandazis.', 100, ['vegetarian', 'breakfast'], false],
                ['Chips (large)', 'Crispy salted chips.', 180, ['vegetarian', 'side'], false],
                ['Kachumbari', 'Fresh tomato, onion and coriander salad.', 80, ['vegetarian', 'side'], false],
            ],
            'Drinks' => [
                ['Soda (500ml)', 'Choose Coke, Fanta or Sprite.', 80, ['vegetarian', 'drink'], false],
                ['Fresh Passion Juice', 'Freshly squeezed passion fruit juice.', 150, ['vegetarian', 'drink'], false],
                ['Bottled Water (500ml)', 'Still drinking water.', 50, ['vegetarian', 'drink'], false],
            ],
        ];

        $categoryOrder = 1;

        foreach ($menu as $categoryName => $items) {
            $category = MenuCategory::updateOrCreate(
                ['name' => $categoryName],
                ['sort_order' => $categoryOrder++, 'is_active' => true]
            );

            foreach ($items as $position => [$name, $description, $price, $tags, $isNew]) {
                MenuItem::updateOrCreate(
                    ['menu_category_id' => $category->id, 'name' => $name],
                    [
                        'description'  => $description,
                        'price'        => $price,
                        'tags'         => $tags,
                        'is_available' => true,
                        'is_new'       => $isNew,
                        'sort_order'   => $position + 1,
                    ]
                );
            }
        }
    }
}

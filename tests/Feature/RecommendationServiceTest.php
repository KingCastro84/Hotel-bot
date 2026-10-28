<?php

namespace Tests\Feature;

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\WhatsAppUser;
use App\Services\RecommendationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecommendationServiceTest extends TestCase
{
    use RefreshDatabase;

    private RecommendationService $recommender;
    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recommender = new RecommendationService();
        $this->categoryId = DB::table('menu_categories')->insertGetId([
            'name'       => 'Everything',
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 08:00 in Nairobi, so the meal period is breakfast.
        Carbon::setTestNow(Carbon::parse('2026-10-28 08:00:00', 'Africa/Nairobi'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function item(string $name, int $price, array $tags = [], bool $available = true): MenuItem
    {
        return MenuItem::create([
            'menu_category_id' => $this->categoryId,
            'name'             => $name,
            'price'            => $price,
            'tags'             => $tags,
            'is_available'     => $available,
        ]);
    }

    private function customer(array $extra = []): WhatsAppUser
    {
        return WhatsAppUser::create(array_merge([
            'phone_number'  => '2547' . random_int(10000000, 99999999),
            'name'          => 'Brian',
            'current_state' => 'MAIN_MENU',
        ], $extra));
    }

    /** Create a placed order containing the given items (one unit each). */
    private function placeOrder(WhatsAppUser $user, array $items): Order
    {
        $order = Order::create([
            'whats_app_user_id' => $user->id,
            'status'            => 'completed',
            'placed_at'         => now(),
        ]);

        foreach ($items as $item) {
            DB::table('order_items')->insert([
                'order_id'     => $order->id,
                'menu_item_id' => $item->id,
                'name'         => $item->name,
                'unit_price'   => $item->price,
                'quantity'     => 1,
                'created_at'   => now(),
                'updated_at'   => now(),
            ]);
        }

        $order->recalculateTotals();

        return $order;
    }

    public function test_new_customer_gets_items_matching_the_time_of_day(): void
    {
        $dinner    = $this->item('Nyama Choma', 800, ['dinner']);
        $breakfast = $this->item('Chapati & Beans', 150, ['breakfast']);

        $picks = $this->recommender->forCustomer($this->customer(), 2);

        $this->assertSame($breakfast->id, $picks[0]['item']->id);
        $this->assertSame('A great choice for breakfast', $picks[0]['reason']);
        $this->assertSame($dinner->id, $picks[1]['item']->id);
    }

    public function test_repeat_favourites_rank_first_with_a_clear_reason(): void
    {
        $user      = $this->customer();
        $burger    = $this->item('Beef Burger', 500, ['lunch']);
        $breakfast = $this->item('Chapati & Beans', 150, ['breakfast']);

        $this->placeOrder($user, [$burger]);
        $this->placeOrder($user, [$burger]);
        $this->placeOrder($user, [$burger]);

        $picks = $this->recommender->forCustomer($user, 2);

        $this->assertSame($burger->id, $picks[0]['item']->id);
        $this->assertSame('You have ordered this 3 times', $picks[0]['reason']);
        $this->assertSame($breakfast->id, $picks[1]['item']->id);
    }

    public function test_unavailable_items_are_never_recommended(): void
    {
        $this->item('Sold Out Special', 900, ['breakfast'], available: false);
        $available = $this->item('Mandazi', 80, ['breakfast']);

        $picks = $this->recommender->forCustomer($this->customer(), 5);

        $this->assertCount(1, $picks);
        $this->assertSame($available->id, $picks[0]['item']->id);
    }

    public function test_dietary_preferences_are_respected(): void
    {
        $this->item('Eggs & Sausage', 280, ['breakfast']);
        $veg = $this->item('Chapati & Beans', 150, ['breakfast', 'vegetarian']);

        $user  = $this->customer(['dietary_preferences' => ['vegetarian']]);
        $picks = $this->recommender->forCustomer($user, 5);

        $this->assertCount(1, $picks);
        $this->assertSame($veg->id, $picks[0]['item']->id);
    }

    public function test_items_already_in_the_cart_can_be_excluded(): void
    {
        $a = $this->item('Chapati', 100, ['breakfast']);
        $b = $this->item('Mandazi', 80, ['breakfast']);

        $picks = $this->recommender->forCustomer($this->customer(), 5, [$a->id]);

        $this->assertCount(1, $picks);
        $this->assertSame($b->id, $picks[0]['item']->id);
    }

    public function test_upsell_suggests_what_other_customers_ordered_together(): void
    {
        $burger = $this->item('Beef Burger', 500, ['lunch']);
        $fries  = $this->item('Fries', 180, ['side']);
        $this->item('Salad', 200, ['side']);

        $other = $this->customer();
        $this->placeOrder($other, [$burger, $fries]);

        $picks = $this->recommender->upsell($this->customer(), [$burger->id], 1);

        $this->assertCount(1, $picks);
        $this->assertSame($fries->id, $picks[0]['item']->id);
        $this->assertSame('Goes well with what is in your order', $picks[0]['reason']);
    }

    public function test_upsell_offers_a_drink_when_the_cart_has_none(): void
    {
        $burger = $this->item('Beef Burger', 500, ['lunch']);
        $soda   = $this->item('Soda', 80, ['drink']);

        $picks = $this->recommender->upsell($this->customer(), [$burger->id], 2);

        $this->assertCount(1, $picks);
        $this->assertSame($soda->id, $picks[0]['item']->id);
        $this->assertSame('Add a drink to your order', $picks[0]['reason']);
    }

    public function test_upsell_does_not_offer_a_drink_when_the_cart_already_has_one(): void
    {
        $soda = $this->item('Soda', 80, ['drink']);
        $this->item('Water', 50, ['drink']);

        $picks = $this->recommender->upsell($this->customer(), [$soda->id], 2);

        $this->assertCount(0, $picks);
    }
}
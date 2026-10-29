<?php

namespace Tests\Feature;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\WhatsAppUser;
use App\Services\CartService;
use App\Services\ConversationService;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConversationServiceTest extends TestCase
{
    use RefreshDatabase;

    private ConversationService $conversation;
    private CartService $cart;
    private LedgerService $ledger;
    private MenuItem $burger;
    private MenuItem $soda;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'restaurant.name'          => 'Test Kitchen',
            'restaurant.delivery_fee'  => 100,
            'restaurant.min_order'     => 0,
            'restaurant.mpesa_till'    => '',
            'restaurant.support_phone' => '',
        ]);

        $this->conversation = app(ConversationService::class);
        $this->cart         = app(CartService::class);
        $this->ledger       = app(LedgerService::class);

        $category = MenuCategory::create(['name' => 'Mains', 'sort_order' => 1]);

        $this->burger = MenuItem::create([
            'menu_category_id' => $category->id,
            'name'             => 'Beef Burger',
            'description'      => 'Grilled beef patty.',
            'price'            => 500,
            'tags'             => ['lunch'],
        ]);

        $this->soda = MenuItem::create([
            'menu_category_id' => $category->id,
            'name'             => 'Soda',
            'price'            => 80,
            'tags'             => ['drink'],
        ]);
    }

    private function customer(array $extra = []): WhatsAppUser
    {
        return WhatsAppUser::create(array_merge([
            'phone_number'  => '2547' . random_int(10000000, 99999999),
            'name'          => 'Amina',
            'current_state' => ConversationService::STATE_MAIN_MENU,
        ], $extra));
    }

    private function say(WhatsAppUser $user, string $text): string
    {
        return $this->conversation->handle($user, $text);
    }

    /** Walk the checkout up to the confirmation screen. */
    private function checkoutPickup(WhatsAppUser $user, string $paymentChoice): string
    {
        $this->say($user, 'checkout');
        $this->say($user, '2');

        return $this->say($user, $paymentChoice);
    }

    public function test_greeting_shows_the_main_menu(): void
    {
        $user  = $this->customer();
        $reply = $this->say($user, 'hi');

        $this->assertStringContainsString('Test Kitchen', $reply);
        $this->assertStringContainsString('1. Browse the menu', $reply);
        $this->assertSame(ConversationService::STATE_MAIN_MENU, $user->current_state);
    }

    public function test_customer_can_browse_choose_an_item_and_add_it_to_the_cart(): void
    {
        $user = $this->customer();

        $this->assertStringContainsString('Mains', $this->say($user, '1'));
        $this->assertStringContainsString('Beef Burger', $this->say($user, '1'));
        $this->assertStringContainsString('How many', $this->say($user, '1'));

        $reply = $this->say($user, '2');
        $this->assertStringContainsString('Added 2 x Beef Burger', $reply);
        $this->assertStringContainsString('Soda', $reply, 'A drink should be suggested.');

        $cart = $this->say($user, 'cart');
        $this->assertStringContainsString('2 x Beef Burger - KES 1,000', $cart);
    }

    public function test_typing_a_food_name_finds_it(): void
    {
        $user = $this->customer();

        $this->assertStringContainsString('How many', $this->say($user, 'burger'));
        $this->assertSame(ConversationService::STATE_QUANTITY, $user->current_state);

        $this->say($user, '0');
        $this->assertStringContainsString('could not find', $this->say($user, 'pizza'));
    }

    public function test_invalid_quantities_are_rejected_and_nothing_is_added(): void
    {
        $user = $this->customer();
        $this->say($user, 'burger');

        $this->assertStringContainsString('Please reply with a number of portions', $this->say($user, 'abc'));
        $this->assertStringContainsString('The most you can add', $this->say($user, '99'));
        $this->assertSame(0, Order::count());
    }

    public function test_pickup_with_cash_places_the_order_and_charges_the_ledger(): void
    {
        $user = $this->customer();
        $this->cart->add($user, $this->burger, 2);

        $this->assertStringContainsString('How would you like to receive', $this->say($user, 'checkout'));
        $this->assertStringContainsString('Cash at pickup', $this->say($user, '2'));

        $confirm = $this->say($user, '1');
        $this->assertStringContainsString('Please confirm your order', $confirm);
        $this->assertStringContainsString('Total: KES 1,000', $confirm);

        $placed = $this->say($user, '1');
        $this->assertStringContainsString('Order placed', $placed);
        $this->assertStringContainsString('ORD-', $placed);
        $this->assertStringContainsString('cash at pickup', $placed);

        $this->assertSame(1, Order::where('status', Order::STATUS_PLACED)->count());
        $this->assertSame(0, Order::where('status', Order::STATUS_DRAFT)->count());
        $this->assertSame(1000, $this->ledger->balance($user));
        $this->assertSame(ConversationService::STATE_MAIN_MENU, $user->current_state);
        $this->assertNotNull($user->fresh()->last_order_at);
    }

    public function test_delivery_adds_the_fee_remembers_the_address_and_asks_for_mpesa(): void
    {
        $user = $this->customer();
        $this->cart->add($user, $this->burger, 1);

        $this->say($user, 'checkout');
        $this->assertStringContainsString('Please type your delivery address', $this->say($user, '1'));
        $this->assertStringContainsString('How would you like to pay', $this->say($user, '12 Moi Avenue, Nairobi'));

        $confirm = $this->say($user, '2');
        $this->assertStringContainsString('Delivery fee: KES 100', $confirm);
        $this->assertStringContainsString('Total: KES 600', $confirm);
        $this->assertStringContainsString('Delivery to: 12 Moi Avenue, Nairobi', $confirm);

        $placed = $this->say($user, '1');
        $this->assertStringContainsString('M-Pesa payment details', $placed);
        $this->assertSame('12 Moi Avenue, Nairobi', $user->fresh()->default_address);
        $this->assertSame(600, $this->ledger->balance($user));
    }

    public function test_a_saved_address_can_be_reused(): void
    {
        $user = $this->customer(['default_address' => '5 Kenyatta Road']);
        $this->cart->add($user, $this->burger, 1);

        $this->say($user, 'checkout');
        $this->assertStringContainsString('Use my saved address: 5 Kenyatta Road', $this->say($user, '1'));
        $this->assertStringContainsString('How would you like to pay', $this->say($user, '1'));
    }

    public function test_account_payment_is_offered_only_with_a_credit_limit(): void
    {
        $noLimit = $this->customer();
        $this->cart->add($noLimit, $this->burger, 1);

        $this->assertStringNotContainsString('Put it on my account', $this->checkoutPaymentScreen($noLimit));

        $withLimit = $this->customer(['credit_limit' => 1000]);
        $this->cart->add($withLimit, $this->burger, 1);

        $this->assertStringContainsString('Put it on my account', $this->checkoutPaymentScreen($withLimit));
    }

    private function checkoutPaymentScreen(WhatsAppUser $user): string
    {
        $this->say($user, 'checkout');

        return $this->say($user, '2');
    }

    public function test_ordering_on_account_creates_a_balance_the_customer_can_see(): void
    {
        $user = $this->customer(['credit_limit' => 1000]);
        $this->cart->add($user, $this->burger, 1);

        $confirm = $this->checkoutPickup($user, '3');
        $this->assertStringContainsString('charged to your account', $confirm);
        $this->assertStringContainsString('KES 500 owed', $confirm);

        $this->assertStringContainsString('added to your account', $this->say($user, '1'));
        $this->assertSame(500, $this->ledger->balance($user));
        $this->assertStringContainsString('You currently owe KES 500.', $this->say($user, 'account'));
    }

    public function test_existing_credit_covers_an_order(): void
    {
        $user = $this->customer();
        $this->ledger->addCredit($user, 1000, 'Refund');
        $this->cart->add($user, $this->burger, 1);

        $confirm = $this->checkoutPickup($user, '1');
        $this->assertStringContainsString('Account credit applied: KES 500', $confirm);
        $this->assertStringContainsString('Nothing to pay now', $confirm);

        $this->assertStringContainsString('Nothing to pay', $this->say($user, '1'));
        $this->assertSame(-500, $this->ledger->balance($user));
    }

    public function test_an_item_that_sells_out_blocks_the_order(): void
    {
        $user = $this->customer();
        $this->cart->add($user, $this->burger, 1);
        $this->checkoutPickup($user, '1');

        $this->burger->update(['is_available' => false]);

        $this->assertStringContainsString('no longer available', $this->say($user, '1'));
        $this->assertSame(Order::STATUS_DRAFT, Order::first()->status);
        $this->assertSame(0, $this->ledger->balance($user));
    }

    public function test_minimum_order_is_enforced(): void
    {
        config(['restaurant.min_order' => 1000]);

        $user = $this->customer();
        $this->cart->add($user, $this->burger, 1);

        $this->assertStringContainsString('The minimum order is KES 1,000', $this->say($user, 'checkout'));
    }

    public function test_cancel_during_checkout_returns_to_the_cart(): void
    {
        $user = $this->customer();
        $this->cart->add($user, $this->burger, 1);

        $this->say($user, 'checkout');

        $this->assertStringContainsString('Your cart', $this->say($user, 'cancel'));
        $this->assertSame(ConversationService::STATE_CART, $user->current_state);
    }

    public function test_an_item_can_be_removed_from_the_cart(): void
    {
        $user = $this->customer();
        $this->cart->add($user, $this->burger, 1);
        $this->cart->add($user, $this->soda, 1);

        $this->say($user, 'cart');
        $this->assertStringContainsString('Which item should I remove', $this->say($user, '3'));

        $reply = $this->say($user, '1');
        $this->assertStringContainsString('Removed Beef Burger', $reply);
        $this->assertStringContainsString('1 x Soda', $reply);
        $this->assertStringNotContainsString('1 x Beef Burger', $reply);
    }

    public function test_the_cart_can_be_cleared(): void
    {
        $user = $this->customer();
        $this->cart->add($user, $this->burger, 1);

        $this->say($user, 'cart');
        $this->assertStringContainsString('cart has been cleared', $this->say($user, '4'));
        $this->assertNull($this->cart->current($user));
    }

    public function test_reorder_puts_the_last_order_back_in_the_cart(): void
    {
        $user  = $this->customer();
        $order = Order::create([
            'whats_app_user_id' => $user->id,
            'status'            => Order::STATUS_COMPLETED,
            'placed_at'         => now()->subDay(),
        ]);
        OrderItem::create([
            'order_id'     => $order->id,
            'menu_item_id' => $this->burger->id,
            'name'         => 'Beef Burger',
            'unit_price'   => 500,
            'quantity'     => 2,
        ]);

        $reply = $this->say($user, 'reorder');

        $this->assertStringContainsString('Added from your last order', $reply);
        $this->assertStringContainsString('2 x Beef Burger', $reply);
        $this->assertSame(ConversationService::STATE_CART, $user->current_state);
    }

    public function test_main_menu_reminds_about_debt_and_shows_the_live_order_status(): void
    {
        $user = $this->customer();
        $this->ledger->adjust($user, 300, 'Opening balance');

        $order = Order::create([
            'whats_app_user_id' => $user->id,
            'status'            => Order::STATUS_PREPARING,
            'total'             => 500,
            'placed_at'         => now(),
        ]);

        $reply = $this->say($user, 'hi');

        $this->assertStringContainsString('outstanding balance of KES 300', $reply);
        $this->assertStringContainsString("Your order {$order->reference} is being prepared.", $reply);
    }

    public function test_recommendations_can_be_requested_by_name(): void
    {
        $user = $this->customer();

        $this->assertStringContainsString('Recommended for you', $this->say($user, 'recommended'));
        $this->assertSame(ConversationService::STATE_ITEM_LIST, $user->current_state);
    }

    public function test_unknown_state_falls_back_to_the_main_menu(): void
    {
        $user = $this->customer(['current_state' => 'WELCOME']);

        $this->assertStringContainsString('1. Browse the menu', $this->say($user, 'zzz'));
    }
}

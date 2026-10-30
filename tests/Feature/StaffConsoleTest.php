<?php

namespace Tests\Feature;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\WhatsAppUser;
use App\Services\LedgerService;
use App\Services\StaffConsoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffConsoleTest extends TestCase
{
    use RefreshDatabase;

    private StaffConsoleService $console;
    private LedgerService $ledger;
    private WhatsAppUser $staff;
    private MenuCategory $category;
    private MenuItem $burger;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'restaurant.name'          => 'Test Kitchen',
            'restaurant.timezone'      => 'Africa/Nairobi',
            'restaurant.delivery_fee'  => 100,
            'restaurant.staff_numbers' => ['254711111111'],
            'services.whatsapp.send_enabled' => false,
        ]);

        $this->console = app(StaffConsoleService::class);
        $this->ledger  = app(LedgerService::class);

        $this->staff = WhatsAppUser::create([
            'phone_number'   => '254711111111',
            'name'           => 'Owner',
            'current_state'  => 'MAIN_MENU',
            'last_active_at' => now(),
        ]);

        $this->category = MenuCategory::create(['name' => 'Mains', 'sort_order' => 1]);
        $this->burger   = $this->makeItem('Beef Burger', 500);
    }

    private function makeItem(string $name, int $price): MenuItem
    {
        return MenuItem::create(['menu_category_id' => $this->category->id, 'name' => $name, 'price' => $price]);
    }

    private function customer(string $phone = '254722222222'): WhatsAppUser
    {
        return WhatsAppUser::create([
            'phone_number'   => $phone,
            'name'           => 'Amina',
            'current_state'  => 'MAIN_MENU',
            'last_active_at' => now(),
        ]);
    }

    /** A placed order of 2 burgers: KES 1,000 for pickup, KES 1,100 for delivery. Charged to the ledger. */
    private function placedOrder(WhatsAppUser $customer, string $fulfillment = 'pickup'): Order
    {
        $order = Order::create([
            'whats_app_user_id' => $customer->id,
            'status'            => Order::STATUS_PLACED,
            'fulfillment'       => $fulfillment,
            'delivery_address'  => $fulfillment === 'delivery' ? '12 Moi Avenue' : null,
            'payment_method'    => 'cash',
            'placed_at'         => now(),
        ]);

        OrderItem::create([
            'order_id'     => $order->id,
            'menu_item_id' => $this->burger->id,
            'name'         => 'Beef Burger',
            'unit_price'   => 500,
            'quantity'     => 2,
        ]);

        $order->recalculateTotals();
        $this->ledger->chargeOrder($order->fresh());

        return $order->fresh();
    }

    private function say(string $text): string
    {
        return $this->console->handle($this->staff, $text);
    }

    public function test_help_lists_the_commands(): void
    {
        $reply = $this->say('!help');

        $this->assertStringContainsString('!orders', $reply);
        $this->assertStringContainsString('!cash', $reply);
        $this->assertStringContainsString('!debtors', $reply);
    }

    public function test_unknown_commands_are_explained(): void
    {
        $this->assertStringContainsString('Unknown staff command "!banana"', $this->say('!banana'));
    }

    public function test_orders_lists_only_active_orders(): void
    {
        $this->assertStringContainsString('No active orders right now.', $this->say('!orders'));

        $customer  = $this->customer();
        $active    = $this->placedOrder($customer);
        $cancelled = $this->placedOrder($customer);
        $cancelled->update(['status' => Order::STATUS_CANCELLED]);
        Order::create(['whats_app_user_id' => $customer->id, 'status' => Order::STATUS_DRAFT]);

        $reply = $this->say('!orders');

        $this->assertStringContainsString($active->reference, $reply);
        $this->assertStringNotContainsString($cancelled->reference, $reply);
    }

    public function test_order_details_show_items_customer_and_payment_state(): void
    {
        $order = $this->placedOrder($this->customer(), 'delivery');

        $reply = $this->say("!order {$order->id}");

        $this->assertStringContainsString('2 x Beef Burger', $reply);
        $this->assertStringContainsString('Amina (254722222222)', $reply);
        $this->assertStringContainsString('Delivery to: 12 Moi Avenue', $reply);
        $this->assertStringContainsString('Unpaid for this order: KES 1,100', $reply);
    }

    public function test_a_delivery_order_moves_through_every_status(): void
    {
        $order = $this->placedOrder($this->customer(), 'delivery');

        $this->assertStringContainsString('is now confirmed.', $this->say("!confirm {$order->id}"));
        $this->assertStringContainsString('is now being prepared.', $this->say("!preparing {$order->id}"));
        $this->assertStringContainsString('is now ready.', $this->say("!ready {$order->id}"));
        $this->assertStringContainsString('is now on the way.', $this->say("!ontheway {$order->id}"));

        $reply = $this->say("!done {$order->id}");

        $this->assertStringContainsString('is now completed.', $reply);
        $this->assertStringContainsString('KES 1,100 is still unpaid', $reply);
        $this->assertNotNull($order->fresh()->completed_at);
    }

    public function test_order_numbers_can_be_typed_as_the_reference(): void
    {
        $order = $this->placedOrder($this->customer());

        $this->assertStringContainsString('is now confirmed.', $this->say("!confirm {$order->reference}"));
    }

    public function test_orders_cannot_go_backwards(): void
    {
        $order = $this->placedOrder($this->customer());
        $this->say("!preparing {$order->id}");

        $this->assertStringContainsString('cannot be set to confirmed', $this->say("!confirm {$order->id}"));
        $this->assertSame(Order::STATUS_PREPARING, $order->fresh()->status);
    }

    public function test_pickup_orders_cannot_be_sent_out_for_delivery(): void
    {
        $order = $this->placedOrder($this->customer(), 'pickup');

        $this->assertStringContainsString('Pickup orders cannot be sent out for delivery', $this->say("!ontheway {$order->id}"));
    }

    public function test_completed_orders_cannot_be_changed(): void
    {
        $order = $this->placedOrder($this->customer());
        $this->say("!done {$order->id}");

        $this->assertStringContainsString('is already completed.', $this->say("!cancel {$order->id}"));
    }

    public function test_cancelling_reverses_the_charge(): void
    {
        $customer = $this->customer();
        $order    = $this->placedOrder($customer);
        $this->assertSame(1000, $this->ledger->balance($customer));

        $this->assertStringContainsString('is now cancelled.', $this->say("!cancel {$order->id}"));
        $this->assertSame(0, $this->ledger->balance($customer));
    }

    public function test_cancelling_twice_never_reverses_twice(): void
    {
        $customer = $this->customer();
        $order    = $this->placedOrder($customer);

        $this->say("!cancel {$order->id}");
        $this->say("!cancel {$order->id}");

        $this->assertSame(0, $this->ledger->balance($customer));
    }

    public function test_cancelling_a_paid_order_leaves_the_customer_a_credit(): void
    {
        $customer = $this->customer();
        $order    = $this->placedOrder($customer);
        $this->say("!cash {$order->id}");

        $reply = $this->say("!cancel {$order->id}");

        $this->assertSame(-1000, $this->ledger->balance($customer));
        $this->assertStringContainsString('credit of KES 1,000', $reply);
    }

    public function test_cash_payment_settles_the_order_and_cannot_be_repeated(): void
    {
        $customer = $this->customer();
        $order    = $this->placedOrder($customer);

        $reply = $this->say("!cash {$order->id}");

        $this->assertStringContainsString('Recorded Cash payment of KES 1,000', $reply);
        $this->assertSame(0, $this->ledger->balance($customer));
        $this->assertStringContainsString('already fully paid', $this->say("!cash {$order->id}"));
    }

    public function test_a_part_payment_leaves_the_rest_owed(): void
    {
        $customer = $this->customer();
        $order    = $this->placedOrder($customer);

        $reply = $this->say("!cash {$order->id} 400");

        $this->assertSame(600, $this->ledger->balance($customer));
        $this->assertStringContainsString('KES 600 owed', $reply);
    }

    public function test_an_mpesa_code_is_recorded_only_once(): void
    {
        $customer = $this->customer();
        $order    = $this->placedOrder($customer);

        $this->assertStringContainsString('Recorded M-Pesa payment of KES 1,000', $this->say("!mpesa {$order->id} qgh7abcd12"));
        $this->assertStringContainsString('already recorded', $this->say("!mpesa {$order->id} QGH7ABCD12"));
        $this->assertSame(0, $this->ledger->balance($customer));
    }

    public function test_a_bad_mpesa_code_is_rejected(): void
    {
        $order = $this->placedOrder($this->customer());

        $this->assertStringContainsString('does not look like an M-Pesa code', $this->say("!mpesa {$order->id} 12"));
    }

    public function test_paying_more_than_the_order_becomes_credit(): void
    {
        $customer = $this->customer();
        $order    = $this->placedOrder($customer);

        $reply = $this->say("!cash {$order->id} 1500");

        $this->assertSame(-500, $this->ledger->balance($customer));
        $this->assertStringContainsString('KES 500 credit', $reply);
    }

    public function test_payments_cannot_be_recorded_on_a_cancelled_order(): void
    {
        $order = $this->placedOrder($this->customer());
        $this->say("!cancel {$order->id}");

        $this->assertStringContainsString('so no payment can be recorded', $this->say("!cash {$order->id}"));
    }

    public function test_balance_shows_what_a_customer_owes(): void
    {
        $this->placedOrder($this->customer());

        $reply = $this->say('!balance 0722222222');

        $this->assertStringContainsString('Amina', $reply);
        $this->assertStringContainsString('Balance: KES 1,000 owed', $reply);
    }

    public function test_unknown_customers_are_reported(): void
    {
        $this->assertStringContainsString('could not find a customer', $this->say('!balance 0799999999'));
    }

    public function test_old_debts_credits_refunds_and_limits_can_be_recorded(): void
    {
        $customer = $this->customer();

        $this->say('!debt 0722222222 1500 Old tab from last year');
        $this->assertSame(1500, $this->ledger->balance($customer));

        $this->say('!credit 0722222222 2000 Goodwill');
        $this->assertSame(-500, $this->ledger->balance($customer));

        $this->say('!refund 0722222222 500 mpesa abcd123456');
        $this->assertSame(0, $this->ledger->balance($customer));

        $reply = $this->say('!limit 0722222222 2000');
        $this->assertSame(2000, $customer->fresh()->credit_limit);
        $this->assertStringContainsString('KES 2,000', $reply);
    }

    public function test_amounts_must_be_whole_positive_numbers(): void
    {
        $this->customer();

        $this->assertStringContainsString('whole number of shillings', $this->say('!debt 0722222222 abc'));
        $this->assertStringContainsString('whole number of shillings', $this->say('!credit 0722222222 0'));
    }

    public function test_items_can_be_marked_sold_out_and_available(): void
    {
        $this->assertStringContainsString('is now sold out', $this->say('!soldout burger'));
        $this->assertFalse($this->burger->fresh()->is_available);

        $this->assertStringContainsString('is available again', $this->say('!available burger'));
        $this->assertTrue($this->burger->fresh()->is_available);
    }

    public function test_ambiguous_item_names_ask_for_more_detail(): void
    {
        $this->makeItem('Beef Stew', 400);

        $this->assertStringContainsString('be more specific', $this->say('!soldout beef'));
        $this->assertTrue($this->burger->fresh()->is_available);
        $this->assertStringContainsString('could not find a menu item', $this->say('!soldout pizza'));
    }

    public function test_today_summarises_sales_payments_and_debt(): void
    {
        $order = $this->placedOrder($this->customer());
        $this->say("!cash {$order->id} 400");

        $reply = $this->say('!today');

        $this->assertStringContainsString('Orders: 1', $reply);
        $this->assertStringContainsString('Sales: KES 1,000', $reply);
        $this->assertStringContainsString('Payments received: KES 400 (Cash KES 400)', $reply);
        $this->assertStringContainsString('Total owed by customers: KES 600', $reply);
    }

    public function test_debtors_lists_who_owes_money(): void
    {
        $this->assertStringContainsString('No customer owes anything', $this->say('!debtors'));

        $this->placedOrder($this->customer());

        $reply = $this->say('!debtors');

        $this->assertStringContainsString('Amina (254722222222): KES 1,000', $reply);
        $this->assertStringContainsString('Total: KES 1,000', $reply);
    }
}

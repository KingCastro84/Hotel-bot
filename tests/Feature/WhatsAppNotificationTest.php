<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\WhatsAppUser;
use App\Services\LedgerService;
use App\Services\StaffConsoleService;
use App\Services\StaffNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppNotificationTest extends TestCase
{
    use RefreshDatabase;

    private WhatsAppUser $staff;
    private WhatsAppUser $customer;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'restaurant.name'          => 'Test Kitchen',
            'restaurant.staff_numbers' => ['254711111111'],
            'services.whatsapp.send_enabled'     => true,
            'services.whatsapp.access_token'     => 'test-token',
            'services.whatsapp.phone_number_id'  => '999',
        ]);

        $this->staff    = $this->person('254711111111', 'Owner', now());
        $this->customer = $this->person('254722222222', 'Amina', now()->subHour());

        $this->order = Order::create([
            'whats_app_user_id' => $this->customer->id,
            'status'            => Order::STATUS_PLACED,
            'fulfillment'       => 'pickup',
            'payment_method'    => 'cash',
            'placed_at'         => now(),
        ]);
        OrderItem::create([
            'order_id'   => $this->order->id,
            'name'       => 'Beef Burger',
            'unit_price' => 500,
            'quantity'   => 2,
        ]);
        $this->order->recalculateTotals();
        app(LedgerService::class)->chargeOrder($this->order->fresh());
    }

    private function person(string $phone, string $name, $lastActive): WhatsAppUser
    {
        return WhatsAppUser::create([
            'phone_number'   => $phone,
            'name'           => $name,
            'current_state'  => 'MAIN_MENU',
            'last_active_at' => $lastActive,
        ]);
    }

    private function whatsAppAccepts(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT1']]], 200)]);
    }

    private function whatsAppFails(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => 'boom'], 500)]);
    }

    private function staffSays(string $text): string
    {
        return app(StaffConsoleService::class)->handle($this->staff, $text);
    }

    public function test_staff_are_alerted_to_a_new_order(): void
    {
        $this->whatsAppAccepts();

        app(StaffNotifier::class)->newOrder($this->order->fresh());

        Http::assertSent(fn ($request) => $request['to'] === '254711111111'
            && str_contains($request['text']['body'], 'New order ' . $this->order->reference)
            && str_contains($request['text']['body'], '2 x Beef Burger'));
    }

    public function test_staff_who_have_been_silent_for_a_day_are_skipped_without_error(): void
    {
        $this->whatsAppAccepts();
        config(['restaurant.staff_numbers' => ['254711111111', '254733333333', '254744444444']]);
        $this->person('254733333333', 'Cook', now()->subDays(3));   // known, but outside the 24-hour window
        // 254744444444 has never messaged the bot at all

        app(StaffNotifier::class)->newOrder($this->order->fresh());

        Http::assertSentCount(1);
    }

    public function test_a_failing_whatsapp_call_never_breaks_ordering(): void
    {
        $this->whatsAppFails();

        app(StaffNotifier::class)->newOrder($this->order->fresh());

        $this->assertTrue(true, 'No exception escaped.');
        $this->assertSame('failed', Message::where('direction', 'outbound')->latest('id')->value('status'));
    }

    public function test_customers_are_told_when_their_order_is_confirmed(): void
    {
        $this->whatsAppAccepts();

        $reply = $this->staffSays("!confirm {$this->order->id}");

        $this->assertStringContainsString('Customer notified on WhatsApp.', $reply);
        Http::assertSent(fn ($request) => $request['to'] === '254722222222'
            && str_contains($request['text']['body'], 'is confirmed'));

        $logged = Message::where('whats_app_user_id', $this->customer->id)->where('direction', 'outbound')->first();
        $this->assertSame('sent', $logged->status);
        $this->assertSame('wamid.OUT1', $logged->wamid);
    }

    public function test_customers_outside_the_24_hour_window_are_not_messaged(): void
    {
        $this->whatsAppAccepts();

        $this->customer->update(['last_active_at' => now()->subDays(3)]);

        $reply = $this->staffSays("!confirm {$this->order->id}");

        $this->assertStringContainsString('has not messaged in the last 24 hours', $reply);
        $this->assertStringContainsString('254722222222', $reply);
        Http::assertNothingSent();
        $this->assertSame(Order::STATUS_CONFIRMED, $this->order->fresh()->status);
    }

    public function test_customers_are_thanked_when_a_payment_is_recorded(): void
    {
        $this->whatsAppAccepts();

        $this->staffSays("!cash {$this->order->id}");

        Http::assertSent(fn ($request) => $request['to'] === '254722222222'
            && str_contains($request['text']['body'], 'Payment of KES 1,000 received')
            && str_contains($request['text']['body'], 'fully settled'));
    }

    public function test_customers_are_told_when_an_order_is_cancelled(): void
    {
        $this->whatsAppAccepts();

        $this->staffSays("!cancel {$this->order->id}");

        Http::assertSent(fn ($request) => $request['to'] === '254722222222'
            && str_contains($request['text']['body'], 'has been cancelled'));
    }
}

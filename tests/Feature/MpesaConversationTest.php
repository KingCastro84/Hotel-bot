<?php

namespace Tests\Feature;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MpesaPayment;
use App\Models\Order;
use App\Models\WhatsAppUser;
use App\Services\CartService;
use App\Services\ConversationService;
use App\Services\LedgerService;
use App\Services\MpesaPayments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MpesaTestHelpers;
use Tests\TestCase;

class MpesaConversationTest extends TestCase
{
    use RefreshDatabase;
    use MpesaTestHelpers;

    private ConversationService $conversation;
    private CartService $cart;
    private LedgerService $ledger;
    private MenuItem $burger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureMpesa();
        config(['restaurant.min_order' => 0, 'restaurant.delivery_fee' => 100]);
        $this->fakeSafaricom();

        $this->conversation = app(ConversationService::class);
        $this->cart         = app(CartService::class);
        $this->ledger       = app(LedgerService::class);

        $category     = MenuCategory::create(['name' => 'Mains', 'sort_order' => 1]);
        $this->burger = MenuItem::create(['menu_category_id' => $category->id, 'name' => 'Beef Burger', 'price' => 500]);
    }

    private function say(WhatsAppUser $user, string $text): string
    {
        return $this->conversation->handle($user, $text);
    }

    private function customerWithCart(): WhatsAppUser
    {
        $user = WhatsAppUser::create([
            'phone_number'   => '254712345678',
            'name'           => 'Amina',
            'current_state'  => 'MAIN_MENU',
            'last_active_at' => now(),
        ]);

        $this->cart->add($user, $this->burger, 1);

        return $user;
    }

    /** checkout, pickup, M-Pesa (the second payment choice), place the order */
    private function orderAndPayByMpesa(WhatsAppUser $user): string
    {
        $this->say($user, 'checkout');
        $this->say($user, '2');
        $this->say($user, '2');

        return $this->say($user, '1');
    }

    /* ------------------------------ at checkout ------------------------------ */

    public function test_choosing_mpesa_sends_a_payment_prompt_to_the_customers_phone(): void
    {
        $user = $this->customerWithCart();

        $reply = $this->orderAndPayByMpesa($user);

        $this->assertStringContainsString('An M-Pesa payment request of KES 500 has been sent to 0712345678.', $reply);
        $this->assertStringContainsString('reply PAY to try again', $reply);
        $this->assertSame(1, MpesaPayment::count());
        $this->assertSame(500, $this->ledger->balance($user));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'processrequest')
            && $request['Amount'] === 500
            && $request['PhoneNumber'] === '254712345678'
            && $request['AccountReference'] === Order::first()->reference);
    }

    public function test_only_what_is_still_owed_is_requested_when_the_customer_has_credit(): void
    {
        $user = $this->customerWithCart();
        $this->ledger->addCredit($user, 200, 'Refund');

        $reply = $this->orderAndPayByMpesa($user);

        $this->assertStringContainsString('An M-Pesa payment request of KES 300', $reply);
        $this->assertSame(300, MpesaPayment::first()->amount);
    }

    public function test_without_online_mpesa_the_customer_is_told_payment_details_will_follow(): void
    {
        $this->configureMpesa(['mpesa.enabled' => false]);
        $user = $this->customerWithCart();

        $reply = $this->orderAndPayByMpesa($user);

        $this->assertStringContainsString('We will send you the M-Pesa payment details shortly', $reply);
        $this->assertSame(0, MpesaPayment::count());
        Http::assertNothingSent();
    }

    public function test_if_safaricom_is_down_the_order_still_stands_and_the_customer_can_retry(): void
    {
        $this->fakeSafaricom(['*/mpesa/stkpush/v1/processrequest' => Http::response(['errorMessage' => 'Service unavailable'], 503)]);
        $user = $this->customerWithCart();

        $reply = $this->orderAndPayByMpesa($user);

        $this->assertStringContainsString('We could not send the M-Pesa request right now. Reply PAY to try again', $reply);
        $this->assertSame(Order::STATUS_PLACED, Order::first()->status);
        $this->assertSame(500, $this->ledger->balance($user));
        $this->assertSame(0, MpesaPayment::count());
    }

    /* ------------------------------ the PAY command ------------------------------ */

    public function test_pay_asks_for_the_latest_unpaid_order(): void
    {
        [$user] = $this->placedMpesaOrder();

        $reply = $this->say($user, 'pay');

        $this->assertStringContainsString('*ORD-0001*', $reply);
        $this->assertStringContainsString('An M-Pesa payment request of KES 650 has been sent to 0712345678.', $reply);
    }

    public function test_pay_can_use_a_different_number(): void
    {
        [$user] = $this->placedMpesaOrder();

        $reply = $this->say($user, 'Pay 0722 111 222');

        $this->assertStringContainsString('sent to 0722111222.', $reply);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'processrequest') && $request['PhoneNumber'] === '254722111222');
    }

    public function test_pressing_pay_twice_quickly_does_not_double_charge(): void
    {
        [$user] = $this->placedMpesaOrder();

        $this->say($user, 'pay');
        $second = $this->say($user, 'pay');

        $this->assertStringContainsString('just sent', $second);
        $this->assertSame(1, MpesaPayment::count());
    }

    public function test_pay_with_nothing_unpaid_says_so(): void
    {
        $user = WhatsAppUser::create(['phone_number' => '254799000111', 'name' => 'Brian', 'current_state' => 'MAIN_MENU', 'last_active_at' => now()]);

        $this->assertStringContainsString('You have no unpaid orders right now.', $this->say($user, 'pay'));
    }

    public function test_pay_for_an_order_that_is_already_paid_says_so(): void
    {
        [$user, $order] = $this->placedMpesaOrder();
        $this->ledger->recordPayment($user, 650, 'cash', null, $order);

        $this->assertStringContainsString('You have no unpaid orders right now.', $this->say($user, 'pay'));
    }

    public function test_pay_when_online_mpesa_is_off_explains(): void
    {
        $this->configureMpesa(['mpesa.enabled' => false]);
        [$user] = $this->placedMpesaOrder();

        $this->assertStringContainsString('not switched on yet', $this->say($user, 'pay'));
    }

    public function test_pay_rejects_a_number_that_cannot_be_a_safaricom_line(): void
    {
        [$user] = $this->placedMpesaOrder();

        $this->assertStringContainsString('does not look like a Safaricom number', $this->say($user, 'pay 0612345678'));
        Http::assertNothingSent();
    }

    public function test_pay_never_asks_for_more_than_is_owed_when_credit_covers_the_order(): void
    {
        [$user] = $this->placedMpesaOrder();
        $this->ledger->addCredit($user, 1000, 'Refund');

        $this->assertStringContainsString('Nothing to pay for ORD-0001', $this->say($user, 'pay'));
        Http::assertNothingSent();
    }

    public function test_the_whole_journey_ends_with_a_settled_account(): void
    {
        [$user, $order] = $this->placedMpesaOrder();

        $this->say($user, 'pay');
        $payment = MpesaPayment::first();
        app(MpesaPayments::class)->handleCallback($this->successCallback($payment->checkout_request_id));

        $this->assertStringContainsString('Your account is fully settled.', $this->say($user, 'account'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\WhatsAppUser;
use App\Services\MpesaPayments;
use App\Services\StaffConsoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MpesaTestHelpers;
use Tests\TestCase;

class MpesaStaffTest extends TestCase
{
    use RefreshDatabase;
    use MpesaTestHelpers;

    private WhatsAppUser $staff;
    private StaffConsoleService $console;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureMpesa(['restaurant.staff_numbers' => ['254711111111']]);
        config([
            'services.whatsapp.send_enabled'    => true,
            'services.whatsapp.access_token'    => 'test-token',
            'services.whatsapp.phone_number_id' => '999',
        ]);
        $this->fakeSafaricom();

        $this->console = app(StaffConsoleService::class);
        $this->staff   = WhatsAppUser::create([
            'phone_number'   => '254711111111',
            'name'           => 'Owner',
            'current_state'  => 'MAIN_MENU',
            'last_active_at' => now(),
        ]);
    }

    public function test_staff_can_send_the_customer_a_payment_request(): void
    {
        [, $order] = $this->placedMpesaOrder();

        $reply = $this->console->handle($this->staff, "!pay {$order->id}");

        $this->assertStringContainsString('Payment request of KES 650 sent to 0712345678 for ORD-0001.', $reply);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'processrequest') && $request['Amount'] === 650);
    }

    public function test_staff_can_name_a_different_number(): void
    {
        [, $order] = $this->placedMpesaOrder();

        $reply = $this->console->handle($this->staff, "!pay {$order->id} 0722111222");

        $this->assertStringContainsString('sent to 0722111222', $reply);
    }

    public function test_staff_are_told_when_online_mpesa_is_off(): void
    {
        $this->configureMpesa(['mpesa.enabled' => false, 'restaurant.staff_numbers' => ['254711111111']]);
        [, $order] = $this->placedMpesaOrder();

        $this->assertStringContainsString('not switched on yet', $this->console->handle($this->staff, "!pay {$order->id}"));
    }

    public function test_staff_cannot_request_payment_for_an_order_that_is_settled(): void
    {
        [, $order] = $this->placedMpesaOrder();
        $this->console->handle($this->staff, "!cash {$order->id}");

        $this->assertStringContainsString('has nothing left to pay', $this->console->handle($this->staff, "!pay {$order->id}"));
    }

    public function test_both_the_customer_and_the_staff_are_told_when_the_money_arrives(): void
    {
        [, $order] = $this->placedMpesaOrder();
        $payment = app(MpesaPayments::class)->request($order, 650);

        app(MpesaPayments::class)->handleCallback($this->successCallback($payment->checkout_request_id));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com')
            && $request['to'] === '254712345678'
            && str_contains($request['text']['body'], 'Payment received! KES 650 by M-Pesa'));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com')
            && $request['to'] === '254711111111'
            && str_contains($request['text']['body'], 'Payment received')
            && str_contains($request['text']['body'], 'ORD-0001')
            && str_contains($request['text']['body'], 'NLJ7RT61SV'));
    }

    public function test_the_help_list_includes_the_new_command(): void
    {
        $this->assertStringContainsString('!pay', $this->console->handle($this->staff, '!help'));
    }
}

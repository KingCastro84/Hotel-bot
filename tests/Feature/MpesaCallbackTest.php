<?php

namespace Tests\Feature;

use App\Models\MpesaPayment;
use App\Services\LedgerService;
use App\Services\MpesaPayments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MpesaTestHelpers;
use Tests\TestCase;

class MpesaCallbackTest extends TestCase
{
    use RefreshDatabase;
    use MpesaTestHelpers;

    private const URL = '/api/mpesa/callback/';

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureMpesa();
        $this->fakeSafaricom();
    }

    public function test_safaricoms_result_is_applied_and_acknowledged(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = app(MpesaPayments::class)->request($order, 650);

        $this->postJson(self::URL . 'cb-secret-token', $this->successCallback($payment->checkout_request_id))
            ->assertOk()
            ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

        $this->assertSame(MpesaPayment::STATUS_PAID, $payment->fresh()->status);
        $this->assertSame(0, app(LedgerService::class)->balance($customer));
    }

    public function test_a_wrong_token_looks_like_a_page_that_does_not_exist(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = app(MpesaPayments::class)->request($order, 650);

        $this->postJson(self::URL . 'not-the-token', $this->successCallback($payment->checkout_request_id))->assertNotFound();

        $this->assertSame(MpesaPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertSame(650, app(LedgerService::class)->balance($customer));
    }

    public function test_nothing_is_accepted_when_no_token_is_configured(): void
    {
        $this->configureMpesa(['mpesa.callback_token' => null]);

        $this->postJson(self::URL . 'anything', [])->assertNotFound();
    }

    public function test_unreadable_posts_are_acknowledged_without_changing_anything(): void
    {
        $this->postJson(self::URL . 'cb-secret-token', ['hello' => 'world'])
            ->assertOk()
            ->assertJson(['ResultCode' => 0]);

        $this->assertSame(0, MpesaPayment::count());
    }

    public function test_the_whatsapp_signature_check_does_not_apply_to_safaricom(): void
    {
        config(['services.whatsapp.verify_signature' => true, 'services.whatsapp.app_secret' => 'secret']);

        [, $order] = $this->placedMpesaOrder();
        $payment = app(MpesaPayments::class)->request($order, 650);

        $this->postJson(self::URL . 'cb-secret-token', $this->successCallback($payment->checkout_request_id))->assertOk();

        $this->assertSame(MpesaPayment::STATUS_PAID, $payment->fresh()->status);
    }
}

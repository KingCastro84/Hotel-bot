<?php

namespace Tests\Feature;

use App\Models\LedgerEntry;
use App\Models\Message;
use App\Models\MpesaPayment;
use App\Models\WhatsAppUser;
use App\Services\LedgerService;
use App\Services\MpesaPayments;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MpesaTestHelpers;
use Tests\TestCase;

class MpesaPaymentsTest extends TestCase
{
    use RefreshDatabase;
    use MpesaTestHelpers;

    private MpesaPayments $payments;
    private LedgerService $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureMpesa();
        $this->fakeSafaricom();

        $this->payments = app(MpesaPayments::class);
        $this->ledger   = app(LedgerService::class);
    }

    private function customerMessages(WhatsAppUser $customer): array
    {
        return Message::where('whats_app_user_id', $customer->id)->where('direction', 'outbound')->pluck('body')->all();
    }

    private function ageIt(MpesaPayment $payment, int $minutes): void
    {
        DB::table('mpesa_payments')->where('id', $payment->id)->update(['created_at' => now()->subMinutes($minutes)]);
    }

    /* ------------------------------ asking for payment ------------------------------ */

    public function test_a_request_creates_a_pending_payment(): void
    {
        [, $order] = $this->placedMpesaOrder();

        $payment = $this->payments->request($order, 650);

        $this->assertSame(MpesaPayment::STATUS_PENDING, $payment->status);
        $this->assertSame('ws_CO_TEST1', $payment->checkout_request_id);
        $this->assertSame(650, $payment->amount);
        $this->assertSame('254712345678', $payment->phone);
    }

    public function test_the_prompt_can_go_to_a_different_number(): void
    {
        [, $order] = $this->placedMpesaOrder();

        $payment = $this->payments->request($order, 650, '0722 111 222');

        $this->assertSame('254722111222', $payment->phone);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'processrequest') && $request['PhoneNumber'] === '254722111222');
    }

    public function test_a_number_that_cannot_be_a_safaricom_line_is_refused_before_calling_safaricom(): void
    {
        [, $order] = $this->placedMpesaOrder();

        try {
            $this->payments->request($order, 650, '0612345678');
            $this->fail('An invalid number should be refused.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('does not look like a Safaricom number', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_a_second_prompt_within_two_minutes_is_refused_to_avoid_double_charging(): void
    {
        [, $order] = $this->placedMpesaOrder();
        $this->payments->request($order, 650);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('just sent');

        $this->payments->request($order, 650);
    }

    public function test_an_old_unanswered_request_is_expired_when_a_new_one_is_sent(): void
    {
        $this->fakeSafaricom(['*/mpesa/stkpush/v1/processrequest' => Http::sequence()
            ->push($this->pushAccepted('ws_CO_A'), 200)
            ->push($this->pushAccepted('ws_CO_B'), 200)]);

        [, $order] = $this->placedMpesaOrder();

        $first = $this->payments->request($order, 650);
        $this->ageIt($first, 5);
        $second = $this->payments->request($order, 650);

        $this->assertSame(MpesaPayment::STATUS_EXPIRED, $first->fresh()->status);
        $this->assertSame(MpesaPayment::STATUS_PENDING, $second->status);
    }

    public function test_nothing_is_sent_for_a_zero_amount(): void
    {
        [, $order] = $this->placedMpesaOrder();

        $this->expectException(DomainException::class);

        $this->payments->request($order, 0);
    }

    /* ------------------------------ successful payment ------------------------------ */

    public function test_a_successful_callback_records_the_payment_and_thanks_the_customer(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);

        $this->payments->handleCallback($this->successCallback($payment->checkout_request_id));

        $payment->refresh();
        $this->assertSame(MpesaPayment::STATUS_PAID, $payment->status);
        $this->assertSame('NLJ7RT61SV', $payment->receipt);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame(0, $this->ledger->balance($customer));
        $this->assertSame(650, $order->fresh()->amountPaid());
        $this->assertStringContainsString('Payment received! KES 650 by M-Pesa (receipt NLJ7RT61SV)', implode("\n", $this->customerMessages($customer)));
    }

    public function test_the_same_result_arriving_twice_is_recorded_once(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);
        $callback = $this->successCallback($payment->checkout_request_id);

        $this->assertNotNull($this->payments->handleCallback($callback));
        $this->assertNull($this->payments->handleCallback($callback));

        $this->assertSame(1, LedgerEntry::where('type', LedgerEntry::TYPE_PAYMENT)->count());
        $this->assertSame(0, $this->ledger->balance($customer));
    }

    public function test_a_payment_that_differs_from_the_request_records_what_was_really_received(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);

        $this->payments->handleCallback($this->successCallback($payment->checkout_request_id, 500));

        $this->assertSame(150, $this->ledger->balance($customer));
    }

    public function test_a_receipt_already_entered_by_staff_is_not_counted_again(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);

        $this->ledger->recordPayment($customer, 650, 'mpesa', 'NLJ7RT61SV', $order, 'staff:254711111111');
        $this->payments->handleCallback($this->successCallback($payment->checkout_request_id));

        $this->assertSame(1, LedgerEntry::where('type', LedgerEntry::TYPE_PAYMENT)->count());
        $this->assertSame(0, $this->ledger->balance($customer));
        $this->assertSame(MpesaPayment::STATUS_PAID, $payment->fresh()->status);
    }

    public function test_a_late_success_for_a_request_we_had_given_up_on_is_still_recorded(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);
        $payment->update(['status' => MpesaPayment::STATUS_EXPIRED]);

        $this->payments->handleCallback($this->successCallback($payment->checkout_request_id));

        $this->assertSame(0, $this->ledger->balance($customer));
        $this->assertSame(MpesaPayment::STATUS_PAID, $payment->fresh()->status);
    }

    /* ------------------------------ failed payment ------------------------------ */

    public function test_a_cancelled_prompt_is_marked_failed_and_the_customer_can_retry(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);

        $this->payments->handleCallback($this->failedCallback($payment->checkout_request_id, 1032));

        $this->assertSame(MpesaPayment::STATUS_FAILED, $payment->fresh()->status);
        $this->assertSame(650, $this->ledger->balance($customer));
        $this->assertStringContainsString('request was cancelled', implode("\n", $this->customerMessages($customer)));
        $this->assertStringContainsString('Reply PAY to try again', implode("\n", $this->customerMessages($customer)));
    }

    public function test_each_failure_reason_is_explained(): void
    {
        $cases = [
            1    => 'balance was not enough',
            1037 => 'timed out',
            2001 => 'PIN entered was wrong',
        ];

        $number = 0;

        foreach ($cases as $code => $expected) {
            $number++;
            $this->fakeSafaricom(['*/mpesa/stkpush/v1/processrequest' => Http::response($this->pushAccepted("ws_CO_F{$number}"), 200)]);

            [$customer, $order] = $this->placedMpesaOrder(650, '2547000000' . str_pad((string) $number, 2, '0', STR_PAD_LEFT));
            $payment = $this->payments->request($order, 650);

            $this->payments->handleCallback($this->failedCallback($payment->checkout_request_id, $code));

            $this->assertStringContainsString($expected, implode("\n", $this->customerMessages($customer)), "Result code {$code}");
        }
    }

    public function test_a_success_after_a_failure_for_the_same_request_is_accepted(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);

        $this->payments->handleCallback($this->failedCallback($payment->checkout_request_id, 1037));
        $this->payments->handleCallback($this->successCallback($payment->checkout_request_id));

        $this->assertSame(MpesaPayment::STATUS_PAID, $payment->fresh()->status);
        $this->assertSame(0, $this->ledger->balance($customer));
    }

    public function test_a_failure_does_not_undo_a_payment_already_recorded(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);

        $this->payments->handleCallback($this->successCallback($payment->checkout_request_id));
        $this->assertNull($this->payments->handleCallback($this->failedCallback($payment->checkout_request_id, 1032)));

        $this->assertSame(MpesaPayment::STATUS_PAID, $payment->fresh()->status);
        $this->assertSame(0, $this->ledger->balance($customer));
    }

    /* ------------------------------ nonsense input ------------------------------ */

    public function test_a_result_for_a_request_we_never_made_is_ignored(): void
    {
        [$customer] = $this->placedMpesaOrder();

        $this->assertNull($this->payments->handleCallback($this->successCallback('ws_CO_UNKNOWN')));
        $this->assertSame(650, $this->ledger->balance($customer));
    }

    public function test_garbage_is_ignored(): void
    {
        $this->assertNull($this->payments->handleCallback([]));
        $this->assertNull($this->payments->handleCallback(['Body' => 'nonsense']));
        $this->assertNull($this->payments->handleCallback(['Body' => ['stkCallback' => ['ResultCode' => 0]]]));
    }

    /* ------------------------------ missing callbacks ------------------------------ */

    public function test_a_missing_callback_is_recovered_by_asking_safaricom(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);
        $this->ageIt($payment, 5);

        $this->fakeSafaricom(['*/mpesa/stkpushquery/v1/query' => Http::response([
            'ResponseCode' => '0', 'ResultCode' => '0', 'ResultDesc' => 'The service request is processed successfully.', 'CheckoutRequestID' => 'ws_CO_TEST1',
        ], 200)]);

        $result = $this->payments->reconcilePending();

        $this->assertSame(['checked' => 1, 'resolved' => 1], $result);
        $this->assertSame(MpesaPayment::STATUS_PAID, $payment->fresh()->status);
        $this->assertSame(0, $this->ledger->balance($customer));
        $this->assertSame(1, LedgerEntry::where('reference', 'STK-ws_CO_TEST1')->count());
    }

    public function test_a_late_callback_after_a_status_check_does_not_pay_twice(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);
        $this->ageIt($payment, 5);

        $this->fakeSafaricom(['*/mpesa/stkpushquery/v1/query' => Http::response(['ResponseCode' => '0', 'ResultCode' => '0', 'ResultDesc' => 'ok'], 200)]);
        $this->payments->reconcilePending();

        $this->assertNull($this->payments->handleCallback($this->successCallback($payment->checkout_request_id)));
        $this->assertSame(1, LedgerEntry::where('type', LedgerEntry::TYPE_PAYMENT)->count());
        $this->assertSame(0, $this->ledger->balance($customer));
    }

    public function test_a_status_check_that_finds_a_cancelled_payment_marks_it_failed(): void
    {
        [$customer, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);
        $this->ageIt($payment, 5);

        $this->fakeSafaricom(['*/mpesa/stkpushquery/v1/query' => Http::response(['ResponseCode' => '0', 'ResultCode' => '1032', 'ResultDesc' => 'Request cancelled by user'], 200)]);

        $this->payments->reconcilePending();

        $this->assertSame(MpesaPayment::STATUS_FAILED, $payment->fresh()->status);
        $this->assertSame(650, $this->ledger->balance($customer));
    }

    public function test_a_payment_safaricom_is_still_processing_is_left_alone_then_given_up_on(): void
    {
        [, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);

        $this->ageIt($payment, 5);
        $this->assertSame(['checked' => 1, 'resolved' => 0], $this->payments->reconcilePending());
        $this->assertSame(MpesaPayment::STATUS_PENDING, $payment->fresh()->status);

        $this->ageIt($payment, 15);
        $this->payments->reconcilePending();
        $this->assertSame(MpesaPayment::STATUS_EXPIRED, $payment->fresh()->status);
    }

    public function test_brand_new_requests_are_not_queried(): void
    {
        [, $order] = $this->placedMpesaOrder();
        $this->payments->request($order, 650);

        $this->assertSame(['checked' => 0, 'resolved' => 0], $this->payments->reconcilePending());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'stkpushquery'));
    }

    public function test_a_payment_stuck_half_processed_goes_back_in_the_queue(): void
    {
        [, $order] = $this->placedMpesaOrder();
        $payment = $this->payments->request($order, 650);

        DB::table('mpesa_payments')->where('id', $payment->id)->update([
            'status'     => MpesaPayment::STATUS_PROCESSING,
            'created_at' => now()->subMinutes(3),
            'updated_at' => now()->subMinutes(10),
        ]);

        $this->payments->reconcilePending();

        $this->assertSame(MpesaPayment::STATUS_PENDING, $payment->fresh()->status);
    }
}

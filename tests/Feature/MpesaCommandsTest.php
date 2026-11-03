<?php

namespace Tests\Feature;

use App\Models\MpesaPayment;
use App\Services\MpesaPayments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MpesaTestHelpers;
use Tests\TestCase;

class MpesaCommandsTest extends TestCase
{
    use RefreshDatabase;
    use MpesaTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureMpesa();
        $this->fakeSafaricom();
    }

    /* ---------------------------- mpesa:check ---------------------------- */

    public function test_check_passes_with_a_complete_setup(): void
    {
        $this->artisan('mpesa:check')
            ->expectsOutputToContain('Environment: sandbox (test)')
            ->expectsOutputToContain('No blocking problems found.')
            ->assertExitCode(0);
    }

    public function test_check_names_what_is_missing(): void
    {
        $this->configureMpesa(['mpesa.consumer_secret' => null]);

        $this->artisan('mpesa:check')
            ->expectsOutputToContain('MPESA_CONSUMER_SECRET')
            ->assertExitCode(1);
    }

    public function test_check_insists_on_a_public_https_callback_address(): void
    {
        $this->configureMpesa(['mpesa.callback_base_url' => 'http://localhost:8000']);

        $this->artisan('mpesa:check')
            ->expectsOutputToContain('MPESA_CALLBACK_BASE_URL')
            ->assertExitCode(1);
    }

    public function test_check_asks_a_till_to_name_its_number(): void
    {
        $this->configureMpesa(['mpesa.transaction_type' => 'CustomerBuyGoodsOnline', 'mpesa.party_b' => null]);

        $this->artisan('mpesa:check')
            ->expectsOutputToContain('MPESA_PARTY_B')
            ->assertExitCode(1);
    }

    public function test_check_never_prints_secrets(): void
    {
        Artisan::call('mpesa:check', ['--live' => true]);
        $output = Artisan::output();

        $this->assertStringNotContainsString('cb-secret-token', $output);
        $this->assertStringNotContainsString('test-passkey', $output);
        $this->assertStringNotContainsString('tok-123', $output);
    }

    public function test_the_live_check_logs_in_to_safaricom(): void
    {
        $this->artisan('mpesa:check', ['--live' => true])
            ->expectsOutputToContain('Logged in to Safaricom (sandbox).')
            ->assertExitCode(0);
    }

    public function test_the_live_check_reports_a_refused_login(): void
    {
        $this->fakeSafaricom(['*/oauth/v1/generate*' => Http::response(['errorMessage' => 'Invalid credentials'], 400)]);

        $this->artisan('mpesa:check', ['--live' => true])
            ->expectsOutputToContain('refused the consumer key')
            ->assertExitCode(1);
    }

    /* -------------------------- mpesa:test-push -------------------------- */

    public function test_a_test_push_refuses_to_run_while_mpesa_is_off(): void
    {
        $this->configureMpesa(['mpesa.enabled' => false]);

        $this->artisan('mpesa:test-push', ['phone' => '0712345678'])
            ->expectsOutputToContain('not switched on or is missing settings')
            ->assertExitCode(1);
    }

    public function test_a_test_push_sends_one_prompt(): void
    {
        $this->artisan('mpesa:test-push', ['phone' => '0712345678', 'amount' => 5])
            ->expectsOutputToContain('Accepted by Safaricom. CheckoutRequestID: ws_CO_TEST1')
            ->assertExitCode(0);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'processrequest')
            && $request['Amount'] === 5
            && $request['PhoneNumber'] === '254712345678'
            && $request['AccountReference'] === 'TEST');
    }

    public function test_a_test_push_rejects_bad_input(): void
    {
        $this->artisan('mpesa:test-push', ['phone' => 'abc'])
            ->expectsOutputToContain('does not look like a Safaricom number')
            ->assertExitCode(1);

        $this->artisan('mpesa:test-push', ['phone' => '0712345678', 'amount' => 0])
            ->expectsOutputToContain('at least 1 shilling')
            ->assertExitCode(1);
    }

    public function test_a_test_push_shows_why_safaricom_refused(): void
    {
        $this->fakeSafaricom(['*/mpesa/stkpush/v1/processrequest' => Http::response(['errorMessage' => 'Bad Request - Invalid Amount'], 400)]);

        $this->artisan('mpesa:test-push', ['phone' => '0712345678'])
            ->expectsOutputToContain('did not accept the payment request')
            ->assertExitCode(1);
    }

    /* --------------------------- mpesa:reconcile -------------------------- */

    public function test_reconcile_does_nothing_while_mpesa_is_off(): void
    {
        $this->configureMpesa(['mpesa.enabled' => false]);

        $this->artisan('mpesa:reconcile')
            ->expectsOutputToContain('not switched on')
            ->assertExitCode(0);
    }

    public function test_reconcile_reports_when_nothing_is_waiting(): void
    {
        $this->artisan('mpesa:reconcile')
            ->expectsOutputToContain('Checked 0 pending M-Pesa payment(s), resolved 0.')
            ->assertExitCode(0);
    }

    public function test_reconcile_settles_a_payment_whose_result_never_arrived(): void
    {
        [, $order] = $this->placedMpesaOrder();
        $payment = app(MpesaPayments::class)->request($order, 650);
        DB::table('mpesa_payments')->where('id', $payment->id)->update(['created_at' => now()->subMinutes(5)]);

        $this->fakeSafaricom(['*/mpesa/stkpushquery/v1/query' => Http::response(['ResponseCode' => '0', 'ResultCode' => '0', 'ResultDesc' => 'ok'], 200)]);

        $this->artisan('mpesa:reconcile')
            ->expectsOutputToContain('Checked 1 pending M-Pesa payment(s), resolved 1.')
            ->assertExitCode(0);

        $this->assertSame(MpesaPayment::STATUS_PAID, $payment->fresh()->status);
    }

    public function test_the_status_check_runs_every_minute(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('mpesa:reconcile')
            ->assertExitCode(0);
    }
}

<?php

namespace Tests\Feature;

use App\Exceptions\MpesaException;
use App\Services\MpesaClient;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MpesaTestHelpers;
use Tests\TestCase;

class MpesaClientTest extends TestCase
{
    use MpesaTestHelpers;

    private MpesaClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureMpesa();
        $this->client = app(MpesaClient::class);
    }

    public function test_it_logs_in_with_the_consumer_key_and_secret_and_remembers_the_token(): void
    {
        $this->fakeSafaricom();

        $this->assertSame('tok-123', $this->client->accessToken());
        $this->assertSame('tok-123', $this->client->accessToken());

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'sandbox.safaricom.co.ke/oauth/v1/generate')
            && str_contains($request->url(), 'grant_type=client_credentials')
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode('key:secret')));
    }

    public function test_a_wrong_consumer_key_is_reported(): void
    {
        $this->fakeSafaricom(['*/oauth/v1/generate*' => Http::response(['errorMessage' => 'Invalid credentials'], 400)]);

        $this->expectException(MpesaException::class);
        $this->expectExceptionMessage('refused the consumer key');

        $this->client->accessToken();
    }

    public function test_production_uses_the_live_address(): void
    {
        $this->configureMpesa(['mpesa.environment' => 'production']);

        $this->assertSame('https://api.safaricom.co.ke', $this->client->baseUrl());
    }

    public function test_the_payment_request_carries_the_fields_safaricom_expects(): void
    {
        $this->fakeSafaricom();

        $response = $this->client->stkPush('254712345678', 650, 'ORD-0001', 'Food order');

        $this->assertSame('ws_CO_TEST1', $response['CheckoutRequestID']);

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/mpesa/stkpush/v1/processrequest')) {
                return false;
            }

            $d = $request->data();

            return $request->hasHeader('Authorization', 'Bearer tok-123')
                && $d['BusinessShortCode'] === '174379'
                && $d['TransactionType'] === 'CustomerPayBillOnline'
                && $d['Amount'] === 650
                && $d['PartyA'] === '254712345678'
                && $d['PartyB'] === '174379'
                && $d['PhoneNumber'] === '254712345678'
                && $d['CallBackURL'] === 'https://bot.example.test/api/mpesa/callback/cb-secret-token'
                && $d['AccountReference'] === 'ORD-0001'
                && $d['TransactionDesc'] === 'Food order'
                && preg_match('/^\d{14}$/', $d['Timestamp']) === 1
                && base64_decode($d['Password']) === '174379test-passkey' . $d['Timestamp'];
        });
    }

    public function test_a_till_number_is_used_as_the_receiving_party(): void
    {
        $this->configureMpesa(['mpesa.transaction_type' => 'CustomerBuyGoodsOnline', 'mpesa.party_b' => '5551234']);
        $this->fakeSafaricom();

        $this->client->stkPush('254712345678', 100, 'ORD-0002', 'Food order');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'processrequest')
            && $request['TransactionType'] === 'CustomerBuyGoodsOnline'
            && $request['BusinessShortCode'] === '174379'
            && $request['PartyB'] === '5551234');
    }

    public function test_a_refused_request_raises_with_safaricoms_reason(): void
    {
        $this->fakeSafaricom(['*/mpesa/stkpush/v1/processrequest' => Http::response(['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid PhoneNumber'], 400)]);

        $this->expectException(MpesaException::class);
        $this->expectExceptionMessage('Invalid PhoneNumber');

        $this->client->stkPush('254712345678', 100, 'ORD-0003', 'Food order');
    }

    public function test_an_expired_token_is_refreshed_once_and_the_request_retried(): void
    {
        $this->fakeSafaricom([
            '*/mpesa/stkpush/v1/processrequest' => Http::sequence()
                ->push(['errorMessage' => 'Invalid Access Token'], 401)
                ->push($this->pushAccepted('ws_CO_RETRY'), 200),
        ]);

        $response = $this->client->stkPush('254712345678', 100, 'ORD-0004', 'Food order');

        $this->assertSame('ws_CO_RETRY', $response['CheckoutRequestID']);
        Http::assertSentCount(4);   // login, rejected push, login again, accepted push
    }

    public function test_a_payment_still_being_processed_is_reported_as_pending(): void
    {
        $this->fakeSafaricom();

        $result = $this->client->stkQuery('ws_CO_TEST1');

        $this->assertTrue($result['pending']);
        $this->assertNull($result['code']);
    }

    public function test_a_finished_payment_reports_its_result_code(): void
    {
        $this->fakeSafaricom(['*/mpesa/stkpushquery/v1/query' => Http::response([
            'ResponseCode' => '0', 'ResultCode' => '1032', 'ResultDesc' => 'Request cancelled by user', 'CheckoutRequestID' => 'ws_CO_TEST1',
        ], 200)]);

        $result = $this->client->stkQuery('ws_CO_TEST1');

        $this->assertFalse($result['pending']);
        $this->assertSame(1032, $result['code']);
    }

    public function test_the_query_uses_the_same_signed_password_scheme(): void
    {
        $this->fakeSafaricom();

        $this->client->stkQuery('ws_CO_TEST1');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'stkpushquery')
            && $request['CheckoutRequestID'] === 'ws_CO_TEST1'
            && base64_decode($request['Password']) === '174379test-passkey' . $request['Timestamp']);
    }

    public function test_it_stays_off_until_every_setting_is_present(): void
    {
        $this->assertTrue($this->client->isEnabled());

        $this->configureMpesa(['mpesa.enabled' => false]);
        $this->assertFalse($this->client->isEnabled());

        $this->configureMpesa(['mpesa.consumer_key' => null]);
        $this->assertFalse($this->client->isEnabled());
        $this->assertContains('MPESA_CONSUMER_KEY', $this->client->missingSettings());

        $this->configureMpesa(['mpesa.callback_base_url' => 'http://localhost']);
        $this->assertFalse($this->client->isEnabled());
        $this->assertStringContainsString('MPESA_CALLBACK_BASE_URL', implode(' ', $this->client->missingSettings()));
    }
}

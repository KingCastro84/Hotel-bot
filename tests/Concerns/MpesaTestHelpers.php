<?php

namespace Tests\Concerns;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\WhatsAppUser;
use App\Services\LedgerService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/** Shared setup for the M-Pesa tests: settings, fake Safaricom, sample payloads. */
trait MpesaTestHelpers
{
    protected function configureMpesa(array $overrides = []): void
    {
        config(array_merge([
            'mpesa.enabled'           => true,
            'mpesa.environment'       => 'sandbox',
            'mpesa.consumer_key'      => 'key',
            'mpesa.consumer_secret'   => 'secret',
            'mpesa.shortcode'         => '174379',
            'mpesa.passkey'           => 'test-passkey',
            'mpesa.transaction_type'  => 'CustomerPayBillOnline',
            'mpesa.party_b'           => null,
            'mpesa.callback_token'    => 'cb-secret-token',
            'mpesa.callback_base_url' => 'https://bot.example.test',
            'restaurant.name'         => 'Test Kitchen',
            'restaurant.mpesa_till'   => '',
            'restaurant.staff_numbers' => [],
        ], $overrides));
    }

    /**
     * Laravel keeps every earlier Http::fake() and the FIRST match wins, so start from a clean slate each time,
     * and put $extra (the more specific answers) before the defaults. The + operator keeps the left-hand value
     * when both arrays have the same key; array_merge would let the default overwrite the override.
     */
    protected function fakeSafaricom(array $extra = [], string $checkoutId = 'ws_CO_TEST1'): void
    {
        Http::swap(new Factory());

        Http::fake($extra + [
            '*/oauth/v1/generate*'                => Http::response(['access_token' => 'tok-123', 'expires_in' => '3599'], 200),
            '*/mpesa/stkpush/v1/processrequest'   => Http::response($this->pushAccepted($checkoutId), 200),
            '*/mpesa/stkpushquery/v1/query'       => Http::response([
                'requestId'    => 'abc',
                'errorCode'    => '500.001.1001',
                'errorMessage' => 'The transaction is being processed',
            ], 500),
            'graph.facebook.com/*'                => Http::response(['messages' => [['id' => 'wamid.OUT1']]], 200),
        ]);
    }

    protected function pushAccepted(string $checkoutId): array
    {
        return [
            'MerchantRequestID'   => '29115-34620561-1',
            'CheckoutRequestID'   => $checkoutId,
            'ResponseCode'        => '0',
            'ResponseDescription' => 'Success. Request accepted for processing',
            'CustomerMessage'     => 'Success. Request accepted for processing',
        ];
    }

    protected function successCallback(string $checkoutId, int $amount = 650, string $receipt = 'NLJ7RT61SV'): array
    {
        return ['Body' => ['stkCallback' => [
            'MerchantRequestID' => '29115-34620561-1',
            'CheckoutRequestID' => $checkoutId,
            'ResultCode'        => 0,
            'ResultDesc'        => 'The service request is processed successfully.',
            'CallbackMetadata'  => ['Item' => [
                ['Name' => 'Amount', 'Value' => $amount],
                ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
                ['Name' => 'TransactionDate', 'Value' => 20261029101500],
                ['Name' => 'PhoneNumber', 'Value' => 254712345678],
            ]],
        ]]];
    }

    protected function failedCallback(string $checkoutId, int $code = 1032, string $description = 'Request cancelled by user'): array
    {
        return ['Body' => ['stkCallback' => [
            'MerchantRequestID' => '29115-34620561-1',
            'CheckoutRequestID' => $checkoutId,
            'ResultCode'        => $code,
            'ResultDesc'        => $description,
        ]]];
    }

    /** @return array{0: WhatsAppUser, 1: Order} a customer with a placed, charged, unpaid order */
    protected function placedMpesaOrder(int $total = 650, string $phone = '254712345678'): array
    {
        $customer = WhatsAppUser::create([
            'phone_number'   => $phone,
            'name'           => 'Amina',
            'current_state'  => 'MAIN_MENU',
            'last_active_at' => now(),
        ]);

        $order = Order::create([
            'whats_app_user_id' => $customer->id,
            'status'            => Order::STATUS_PLACED,
            'fulfillment'       => 'pickup',
            'payment_method'    => 'mpesa',
            'placed_at'         => now(),
        ]);

        OrderItem::create([
            'order_id'   => $order->id,
            'name'       => 'Test meal',
            'unit_price' => $total,
            'quantity'   => 1,
        ]);

        $order->recalculateTotals();
        app(LedgerService::class)->chargeOrder($order->fresh());

        return [$customer, $order->fresh()];
    }
}

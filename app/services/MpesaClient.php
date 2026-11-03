<?php

namespace App\Services;

use App\Exceptions\MpesaException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Talks to Safaricom's Daraja API (M-Pesa Express, also called STK push).
 * Never logs request bodies: the Password field contains the passkey.
 */
class MpesaClient
{
    public function isEnabled(): bool
    {
        return (bool) config('mpesa.enabled') && $this->missingSettings() === [];
    }

    /** @return array<int, string> names of settings that are missing or unusable */
    public function missingSettings(): array
    {
        $missing = [];

        foreach (['consumer_key' => 'MPESA_CONSUMER_KEY', 'consumer_secret' => 'MPESA_CONSUMER_SECRET',
                  'shortcode' => 'MPESA_SHORTCODE', 'passkey' => 'MPESA_PASSKEY',
                  'callback_token' => 'MPESA_CALLBACK_TOKEN'] as $key => $env) {
            if (empty(config("mpesa.{$key}"))) {
                $missing[] = $env;
            }
        }

        if (! str_starts_with($this->callbackBase(), 'https://')) {
            $missing[] = 'MPESA_CALLBACK_BASE_URL (a public address starting with https://)';
        }

        return $missing;
    }

    public function baseUrl(): string
    {
        return config('mpesa.environment') === 'production'
            ? 'https://api.safaricom.co.ke'
            : 'https://sandbox.safaricom.co.ke';
    }

    public function callbackBase(): string
    {
        return rtrim((string) config('mpesa.callback_base_url'), '/');
    }

    public function callbackUrl(): string
    {
        return $this->callbackBase() . '/api/mpesa/callback/' . config('mpesa.callback_token');
    }

    public function accessToken(): string
    {
        return Cache::remember($this->tokenCacheKey(), 3000, function () {
            try {
                $response = Http::withBasicAuth((string) config('mpesa.consumer_key'), (string) config('mpesa.consumer_secret'))
                    ->timeout(20)
                    ->get($this->baseUrl() . '/oauth/v1/generate', ['grant_type' => 'client_credentials']);
            } catch (ConnectionException $e) {
                throw new MpesaException('Could not reach Safaricom to log in.');
            }

            if ($response->failed() || ! $response->json('access_token')) {
                throw new MpesaException('Safaricom refused the consumer key and secret (HTTP ' . $response->status() . ').');
            }

            return (string) $response->json('access_token');
        });
    }

    /**
     * Ask the customer's phone for payment.
     *
     * @return array<string, mixed> Safaricom's response, including CheckoutRequestID
     *
     * @throws MpesaException
     */
    public function stkPush(string $phone, int $amount, string $reference, string $description): array
    {
        $timestamp = $this->timestamp();
        $shortcode = (string) config('mpesa.shortcode');

        $response = $this->post('/mpesa/stkpush/v1/processrequest', [
            'BusinessShortCode' => $shortcode,
            'Password'          => $this->password($timestamp),
            'Timestamp'         => $timestamp,
            'TransactionType'   => config('mpesa.transaction_type'),
            'Amount'            => $amount,
            'PartyA'            => $phone,
            'PartyB'            => config('mpesa.party_b') ?: $shortcode,
            'PhoneNumber'       => $phone,
            'CallBackURL'       => $this->callbackUrl(),
            'AccountReference'  => mb_substr($reference, 0, 12),
            'TransactionDesc'   => mb_substr($description, 0, 13),
        ]);

        $data = (array) $response->json();

        if ($response->failed() || (string) ($data['ResponseCode'] ?? '') !== '0' || empty($data['CheckoutRequestID'])) {
            $reason = $data['errorMessage'] ?? $data['ResponseDescription'] ?? ('HTTP ' . $response->status());

            throw new MpesaException('Safaricom did not accept the payment request: ' . $reason);
        }

        return $data;
    }

    /**
     * Ask Safaricom how a payment request ended. Used when the callback never arrived.
     *
     * @return array{pending: bool, code: ?int, description: string}
     *
     * @throws MpesaException
     */
    public function stkQuery(string $checkoutRequestId): array
    {
        $timestamp = $this->timestamp();

        $response = $this->post('/mpesa/stkpushquery/v1/query', [
            'BusinessShortCode' => (string) config('mpesa.shortcode'),
            'Password'          => $this->password($timestamp),
            'Timestamp'         => $timestamp,
            'CheckoutRequestID' => $checkoutRequestId,
        ]);

        $data = (array) $response->json();

        // While Safaricom is still processing, it answers with an error and no ResultCode.
        if (! isset($data['ResultCode'])) {
            return [
                'pending'     => true,
                'code'        => null,
                'description' => (string) ($data['errorMessage'] ?? $data['ResponseDescription'] ?? 'Still processing'),
            ];
        }

        return [
            'pending'     => false,
            'code'        => (int) $data['ResultCode'],
            'description' => (string) ($data['ResultDesc'] ?? ''),
        ];
    }

    private function post(string $path, array $body): Response
    {
        try {
            $response = $this->send($path, $body);

            // An expired token is the one error worth one automatic retry.
            if ($response->status() === 401) {
                Cache::forget($this->tokenCacheKey());
                $response = $this->send($path, $body);
            }

            return $response;
        } catch (ConnectionException $e) {
            throw new MpesaException('Could not reach Safaricom.');
        }
    }

    private function send(string $path, array $body): Response
    {
        return Http::withToken($this->accessToken())->acceptJson()->timeout(30)->post($this->baseUrl() . $path, $body);
    }

    /** Daraja expects East Africa Time, whatever the server clock says. */
    private function timestamp(): string
    {
        return now('Africa/Nairobi')->format('YmdHis');
    }

    private function password(string $timestamp): string
    {
        return base64_encode(config('mpesa.shortcode') . config('mpesa.passkey') . $timestamp);
    }

    private function tokenCacheKey(): string
    {
        return 'mpesa.access_token.' . md5(config('mpesa.environment') . '|' . config('mpesa.consumer_key'));
    }
}

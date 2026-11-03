<?php

namespace App\Services;

use App\Exceptions\MpesaException;
use App\Models\MpesaPayment;
use App\Models\Order;
use App\Support\Money;
use App\Support\Phone;
use DomainException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The payment side of M-Pesa: ask a customer to pay, and apply Safaricom's answer to the ledger.
 *
 * A result is applied at most once per payment request, whether it arrives as the callback, as
 * the answer to a status query, or both. Money is recorded in the ledger with the M-Pesa receipt
 * as its reference, so even a manual !mpesa entry for the same receipt can never count twice.
 */
class MpesaPayments
{
    private const FAILURE_REASONS = [
        1    => 'The M-Pesa balance was not enough.',
        1032 => 'The M-Pesa request was cancelled.',
        1037 => 'The M-Pesa request timed out because it was not answered in time.',
        2001 => 'The M-Pesa PIN entered was wrong.',
    ];

    public function __construct(
        private MpesaClient $client,
        private LedgerService $ledger,
        private OutboundMessenger $messenger,
        private StaffNotifier $staff,
    ) {
    }

    public function enabled(): bool
    {
        return $this->client->isEnabled();
    }

    /**
     * Send a payment prompt to the customer's phone.
     *
     * @throws DomainException with a message that is safe to show the customer
     * @throws MpesaException  when Safaricom cannot be reached or refuses
     */
    public function request(Order $order, int $amount, ?string $phone = null): MpesaPayment
    {
        if (! $this->enabled()) {
            throw new MpesaException('M-Pesa online payments are not switched on.');
        }

        if ($amount < 1) {
            throw new DomainException('There is nothing to pay for this order.');
        }

        $order->loadMissing('user');

        $number = Phone::normalize($phone ?: $order->user->phone_number);

        if (! preg_match('/^254[17]\d{8}$/', $number)) {
            throw new DomainException('That does not look like a Safaricom number. Use a format like 0712345678.');
        }

        $justSent = MpesaPayment::where('order_id', $order->id)
            ->where('status', MpesaPayment::STATUS_PENDING)
            ->where('created_at', '>=', now()->subMinutes(2))
            ->exists();

        if ($justSent) {
            throw new DomainException('A payment request was just sent. Please enter your M-Pesa PIN on your phone, or wait a minute and reply PAY again.');
        }

        $response = $this->client->stkPush($number, $amount, $order->reference, 'Food order');

        // An older request that was never answered can no longer be paid; stop waiting for it.
        MpesaPayment::where('order_id', $order->id)
            ->where('status', MpesaPayment::STATUS_PENDING)
            ->update(['status' => MpesaPayment::STATUS_EXPIRED]);

        return MpesaPayment::create([
            'order_id'            => $order->id,
            'whats_app_user_id'   => $order->whats_app_user_id,
            'phone'               => $number,
            'amount'              => $amount,
            'merchant_request_id' => $response['MerchantRequestID'] ?? null,
            'checkout_request_id' => $response['CheckoutRequestID'],
            'status'              => MpesaPayment::STATUS_PENDING,
        ]);
    }

    /** Apply the callback Safaricom posts to our address. Returns the payment it changed, if any. */
    public function handleCallback(array $payload): ?MpesaPayment
    {
        $callback = $payload['Body']['stkCallback'] ?? null;

        if (! is_array($callback) || empty($callback['CheckoutRequestID'])) {
            return null;
        }

        $payment = MpesaPayment::where('checkout_request_id', $callback['CheckoutRequestID'])->first();

        if (! $payment) {
            Log::warning('M-Pesa callback for a request this app did not make (for example a test push).', [
                'checkout_request_id' => $callback['CheckoutRequestID'],
                'result_code'         => $callback['ResultCode'] ?? null,
                'result_desc'         => $callback['ResultDesc'] ?? null,
            ]);

            return null;
        }

        $metadata = [];

        foreach ($callback['CallbackMetadata']['Item'] ?? [] as $item) {
            if (isset($item['Name'])) {
                $metadata[$item['Name']] = $item['Value'] ?? null;
            }
        }

        return $this->applyResult(
            $payment,
            (int) ($callback['ResultCode'] ?? 1),
            (string) ($callback['ResultDesc'] ?? ''),
            $metadata,
            $payload
        );
    }

    /**
     * Apply an outcome once. Returns the updated payment, or null when it was already handled.
     *
     * @param array<string, mixed>|null $metadata
     */
    public function applyResult(MpesaPayment $payment, int $resultCode, string $description, ?array $metadata = null, ?array $raw = null): ?MpesaPayment
    {
        // Claim the payment so a callback and a status check arriving together cannot both apply it.
        // A success is also accepted for a payment we had wrongly given up on.
        $claimable = $resultCode === 0
            ? [MpesaPayment::STATUS_PENDING, MpesaPayment::STATUS_EXPIRED, MpesaPayment::STATUS_FAILED]
            : [MpesaPayment::STATUS_PENDING, MpesaPayment::STATUS_EXPIRED];

        $claimed = MpesaPayment::whereKey($payment->id)->whereIn('status', $claimable)
            ->update(['status' => MpesaPayment::STATUS_PROCESSING]);

        if ($claimed !== 1) {
            return null;
        }

        try {
            $payment = $payment->fresh(['order.user']);

            return $resultCode === 0
                ? $this->markPaid($payment, $description, $metadata ?? [], $raw)
                : $this->markFailed($payment, $resultCode, $description, $raw);
        } catch (Throwable $e) {
            // Let the next status check try again instead of leaving the payment stuck.
            MpesaPayment::whereKey($payment->id)->update(['status' => MpesaPayment::STATUS_PENDING]);

            throw $e;
        }
    }

    /**
     * Ask Safaricom about payments whose callback never came. Run every minute by the scheduler.
     *
     * @return array{checked: int, resolved: int}
     */
    public function reconcilePending(): array
    {
        // A payment stuck half-processed (for example the server stopped) goes back in the queue.
        MpesaPayment::where('status', MpesaPayment::STATUS_PROCESSING)
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->update(['status' => MpesaPayment::STATUS_PENDING]);

        $checked  = 0;
        $resolved = 0;

        $payments = MpesaPayment::where('status', MpesaPayment::STATUS_PENDING)
            ->where('created_at', '<=', now()->subMinutes(2))
            ->where('created_at', '>=', now()->subDay())
            ->get();

        foreach ($payments as $payment) {
            $checked++;

            try {
                $result = $this->client->stkQuery($payment->checkout_request_id);
            } catch (MpesaException $e) {
                Log::warning('M-Pesa status check failed: ' . $e->getMessage());
                continue;
            }

            if ($result['pending']) {
                if ($payment->created_at->lte(now()->subMinutes(10))) {
                    $payment->update(['status' => MpesaPayment::STATUS_EXPIRED]);
                }
                continue;
            }

            if ($this->applyResult($payment, (int) $result['code'], $result['description'])) {
                $resolved++;
            }
        }

        return ['checked' => $checked, 'resolved' => $resolved];
    }

    /* ------------------------------------------------------------------ */

    private function markPaid(MpesaPayment $payment, string $description, array $metadata, ?array $raw): MpesaPayment
    {
        $order    = $payment->order;
        $customer = $order->user;

        $received = (int) round((float) ($metadata['Amount'] ?? $payment->amount));
        $received = $received >= 1 ? $received : $payment->amount;
        $receipt  = isset($metadata['MpesaReceiptNumber']) ? (string) $metadata['MpesaReceiptNumber'] : null;

        if ($received !== $payment->amount) {
            Log::warning("M-Pesa paid {$received} but {$payment->amount} was requested for {$order->reference}; recording what was received.");
        }

        // The receipt makes this idempotent. A status check has no receipt, so the request id stands in.
        $this->ledger->recordPayment($customer, $received, 'mpesa', $receipt ?: 'STK-' . $payment->checkout_request_id, $order, 'mpesa');

        $payment->update([
            'status'           => MpesaPayment::STATUS_PAID,
            'result_code'      => 0,
            'result_desc'      => mb_substr($description, 0, 250),
            'receipt'          => $receipt,
            'paid_at'          => now(),
            'callback_payload' => $raw,
        ]);

        $this->messenger->sendToUser($customer, implode("\n", [
            'Payment received! ' . Money::format($received) . ' by M-Pesa' . ($receipt ? " (receipt {$receipt})" : '') . " for {$order->reference}. Thank you!",
            $this->ledger->describe($this->ledger->balance($customer)),
        ]));

        $this->staff->paymentReceived($order, $received, $receipt);

        return $payment->fresh();
    }

    private function markFailed(MpesaPayment $payment, int $resultCode, string $description, ?array $raw): MpesaPayment
    {
        $order    = $payment->order;
        $customer = $order->user;

        $payment->update([
            'status'           => MpesaPayment::STATUS_FAILED,
            'result_code'      => $resultCode,
            'result_desc'      => mb_substr($description, 0, 250),
            'callback_payload' => $raw,
        ]);

        $reason = self::FAILURE_REASONS[$resultCode] ?? 'The M-Pesa payment did not go through.';

        $this->messenger->sendToUser($customer, "{$reason} Your order {$order->reference} is still open. Reply PAY to try again, or PAY 07xxxxxxxx to use a different number.");

        return $payment->fresh();
    }
}

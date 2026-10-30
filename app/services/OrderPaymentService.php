<?php

namespace App\Services;

use App\Models\LedgerEntry;
use App\Models\Order;
use App\Support\Money;
use DomainException;

class OrderPaymentService
{
    public function __construct(
        private LedgerService $ledger,
        private OutboundMessenger $messenger,
    ) {
    }

    /**
     * Record money received for an order. Leave $amount null to take the unpaid rest of the order.
     * A repeated M-Pesa reference is recognised and recorded only once.
     *
     * @return array{created: bool, amount: int, balance: int, notified: string}
     *
     * @throws DomainException with a message that is safe to show staff
     */
    public function record(Order $order, ?int $amount, string $method, ?string $reference, string $by): array
    {
        $order->loadMissing('user');

        if ($reference !== null) {
            $existing = LedgerEntry::where('reference', $reference)->first();

            if ($existing) {
                return [
                    'created'  => false,
                    'amount'   => abs((int) $existing->amount),
                    'balance'  => $this->ledger->balance($order->user),
                    'notified' => 'none',
                ];
            }
        }

        if (in_array($order->status, [Order::STATUS_DRAFT, Order::STATUS_CANCELLED], true)) {
            throw new DomainException("{$order->reference} is " . Order::STATUS_LABELS[$order->status] . ', so no payment can be recorded for it.');
        }

        $remaining = max(0, (int) $order->total - $order->amountPaid());
        $amount  ??= $remaining;

        if ($amount <= 0) {
            throw new DomainException("{$order->reference} is already fully paid.");
        }

        $this->ledger->recordPayment($order->user, $amount, $method, $reference, $order, $by);

        $balance = $this->ledger->balance($order->user);
        $message = 'Payment of ' . Money::format($amount) . " received for {$order->reference}. Thank you!\n" . $this->ledger->describe($balance);

        return [
            'created'  => true,
            'amount'   => $amount,
            'balance'  => $balance,
            'notified' => $this->messenger->sendToUser($order->user, $message),
        ];
    }
}

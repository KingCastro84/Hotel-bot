<?php

namespace App\Services;

use App\Models\Order;
use DomainException;
use Illuminate\Support\Facades\DB;

class OrderStatusService
{
    private const RANK = [
        Order::STATUS_PLACED           => 1,
        Order::STATUS_CONFIRMED        => 2,
        Order::STATUS_PREPARING        => 3,
        Order::STATUS_READY            => 4,
        Order::STATUS_OUT_FOR_DELIVERY => 5,
        Order::STATUS_COMPLETED        => 6,
    ];

    public function __construct(
        private LedgerService $ledger,
        private OutboundMessenger $messenger,
    ) {
    }

    /**
     * Move an order forward (or cancel it) and tell the customer.
     * Orders only move forward; skipping a step is allowed. Cancelling reverses the charge.
     *
     * @return array{order: Order, notified: string}
     *
     * @throws DomainException with a message that is safe to show staff
     */
    public function transition(Order $order, string $target, string $by): array
    {
        $current = $order->status;
        $label   = Order::STATUS_LABELS;

        if ($current === Order::STATUS_DRAFT) {
            throw new DomainException("{$order->reference} is still a cart and has not been placed.");
        }

        if (in_array($current, [Order::STATUS_COMPLETED, Order::STATUS_CANCELLED], true)) {
            throw new DomainException("{$order->reference} is already {$label[$current]}.");
        }

        if ($target === Order::STATUS_CANCELLED) {
            DB::transaction(function () use ($order, $by) {
                $order->update(['status' => Order::STATUS_CANCELLED]);
                $this->ledger->reverseOrderCharge($order, $by);
            });
        } else {
            if (! isset(self::RANK[$target])) {
                throw new DomainException('Unknown order status.');
            }

            if (self::RANK[$target] <= self::RANK[$current]) {
                throw new DomainException("{$order->reference} is already {$label[$current]}, so it cannot be set to {$label[$target]}.");
            }

            if ($target === Order::STATUS_OUT_FOR_DELIVERY && $order->fulfillment !== 'delivery') {
                throw new DomainException('Pickup orders cannot be sent out for delivery. Use !done when the customer collects.');
            }

            $attributes = ['status' => $target];

            if ($target === Order::STATUS_COMPLETED) {
                $attributes['completed_at'] = now();
            }

            $order->update($attributes);
        }

        $order = $order->fresh(['user']);

        return ['order' => $order, 'notified' => $this->notifyCustomer($order)];
    }

    public function customerMessage(Order $order): ?string
    {
        $ref      = $order->reference;
        $delivery = $order->fulfillment === 'delivery';

        return match ($order->status) {
            Order::STATUS_CONFIRMED        => "Good news! Your order {$ref} is confirmed.",
            Order::STATUS_PREPARING        => "Your order {$ref} is now being prepared.",
            Order::STATUS_READY            => $delivery
                ? "Your order {$ref} is ready and will leave for you shortly."
                : "Your order {$ref} is ready for collection.",
            Order::STATUS_OUT_FOR_DELIVERY => "Your order {$ref} is on the way to you.",
            Order::STATUS_COMPLETED        => "Your order {$ref} is complete. Thank you for choosing " . config('restaurant.name') . '! Reply MENU to order again.',
            Order::STATUS_CANCELLED        => "Your order {$ref} has been cancelled. " . $this->ledger->describe($this->ledger->balance($order->user)),
            default                        => null,
        };
    }

    /** @return string sent | failed | not_sent | outside_window | none */
    private function notifyCustomer(Order $order): string
    {
        $message = $this->customerMessage($order);

        return $message === null ? 'none' : $this->messenger->sendToUser($order->user, $message);
    }
}

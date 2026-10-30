<?php

namespace App\Services;

use App\Models\Order;
use App\Models\WhatsAppUser;
use App\Support\Money;
use App\Support\Phone;
use Illuminate\Support\Facades\Log;
use Throwable;

class StaffNotifier
{
    public function __construct(private OutboundMessenger $messenger)
    {
    }

    /** @return array<int, string> staff numbers in international digits form */
    public function numbers(): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn ($n) => Phone::normalize((string) $n), (array) config('restaurant.staff_numbers', []))
        )));
    }

    public function isStaff(string $phone): bool
    {
        return in_array(Phone::normalize($phone), $this->numbers(), true);
    }

    /** Tell every staff member about a new order. Never throws: ordering must not fail because an alert did. */
    public function newOrder(Order $order): void
    {
        try {
            $text = $this->orderAlert($order);

            foreach ($this->numbers() as $number) {
                $staff = WhatsAppUser::where('phone_number', $number)->first();

                if (! $staff) {
                    Log::warning("Staff number {$number} has never messaged the bot, so the new-order alert was not delivered. Ask them to send !help.");
                    continue;
                }

                if ($this->messenger->sendToUser($staff, $text) === 'outside_window') {
                    Log::warning("Staff number {$number} has not messaged the bot in 24 hours, so the new-order alert was not delivered. Ask them to send !help.");
                }
            }
        } catch (Throwable $e) {
            Log::error('Staff alert failed: ' . $e->getMessage());
        }
    }

    public function orderAlert(Order $order): string
    {
        $order->loadMissing('items', 'user');

        $lines = [
            "*New order {$order->reference}*",
            'Customer: ' . ($order->user->name ?: 'Guest') . " ({$order->user->phone_number})",
            '',
        ];

        foreach ($order->items as $line) {
            $lines[] = "{$line->quantity} x {$line->name}";
        }

        $payment = match ($order->payment_method) {
            'mpesa'   => 'M-Pesa (payment to be confirmed)',
            'account' => 'On account',
            default   => 'Cash',
        };

        array_push(
            $lines,
            '',
            'Total: ' . Money::format((int) $order->total),
            $order->fulfillment === 'delivery' ? "Delivery to: {$order->delivery_address}" : 'Pickup',
            "Payment: {$payment}",
            '',
            "Reply !confirm {$order->id} to accept it, or !order {$order->id} for details."
        );

        return implode("\n", $lines);
    }
}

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
            $this->alert($this->orderAlert($order), 'new-order');
        } catch (Throwable $e) {
            Log::error('Staff alert failed: ' . $e->getMessage());
        }
    }

    /** Tell every staff member that money arrived. Never throws. */
    public function paymentReceived(Order $order, int $amount, ?string $receipt): void
    {
        try {
            $order->loadMissing('user');

            $this->alert(
                "*Payment received*\n{$order->reference} - " . Money::format($amount) . ' by M-Pesa' . ($receipt ? " ({$receipt})" : '')
                . "\nCustomer: " . ($order->user->name ?: 'Guest') . " ({$order->user->phone_number})",
                'payment'
            );
        } catch (Throwable $e) {
            Log::error('Staff payment alert failed: ' . $e->getMessage());
        }
    }

    /** Send a report to every staff member who has messaged the bot in the last 24 hours. Never throws. */
    public function report(string $text): void
    {
        try {
            $this->alert($text, 'daily-report');
        } catch (Throwable $e) {
            Log::error('Staff report failed: ' . $e->getMessage());
        }
    }

    private function alert(string $text, string $kind): void
    {
        foreach ($this->numbers() as $number) {
            $staff = WhatsAppUser::where('phone_number', $number)->first();

            if (! $staff) {
                Log::warning("Staff number {$number} has never messaged the bot, so the {$kind} alert was not delivered. Ask them to send !help.");
                continue;
            }

            if ($this->messenger->sendToUser($staff, $text) === 'outside_window') {
                Log::warning("Staff number {$number} has not messaged the bot in 24 hours, so the {$kind} alert was not delivered. Ask them to send !help.");
            }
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

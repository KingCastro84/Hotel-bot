<?php

namespace App\Services;

use App\Exceptions\MpesaException;
use App\Models\LedgerEntry;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\WhatsAppUser;
use App\Support\Money;
use App\Support\Phone;
use DomainException;

/**
 * The staff console: commands that start with "!" sent by a staff WhatsApp number.
 * Staff numbers are set in RESTAURANT_STAFF_NUMBERS. Everyone else is a normal customer.
 */
class StaffConsoleService
{
    private const ACTIVE = [
        Order::STATUS_PLACED,
        Order::STATUS_CONFIRMED,
        Order::STATUS_PREPARING,
        Order::STATUS_READY,
        Order::STATUS_OUT_FOR_DELIVERY,
    ];

    private const STATUS_COMMANDS = [
        'confirm'  => Order::STATUS_CONFIRMED,
        'preparing' => Order::STATUS_PREPARING,
        'ready'    => Order::STATUS_READY,
        'ontheway' => Order::STATUS_OUT_FOR_DELIVERY,
        'done'     => Order::STATUS_COMPLETED,
        'cancel'   => Order::STATUS_CANCELLED,
    ];

    public function __construct(
        private OrderStatusService $statuses,
        private OrderPaymentService $payments,
        private LedgerService $ledger,
        private MpesaPayments $mpesaPayments,
    ) {
    }

    public function handle(WhatsAppUser $staff, string $raw): string
    {
        $parts   = preg_split('/\s+/', trim(ltrim(trim($raw), '!'))) ?: [];
        $command = strtolower((string) array_shift($parts));
        $by      = 'staff:' . $staff->phone_number;

        try {
            return match (true) {
                $command === '' || $command === 'help' => $this->help(),
                $command === 'orders'                   => $this->orders(),
                $command === 'order'                    => $this->orderDetails($parts),
                isset(self::STATUS_COMMANDS[$command])  => $this->changeStatus(self::STATUS_COMMANDS[$command], $parts, $by),
                $command === 'cash'                     => $this->cash($parts, $by),
                $command === 'mpesa'                    => $this->mpesa($parts, $by),
                $command === 'pay'                      => $this->pay($parts),
                $command === 'balance'                  => $this->balance($parts),
                $command === 'debt'                     => $this->debt($parts, $by),
                $command === 'credit'                   => $this->credit($parts, $by),
                $command === 'refund'                   => $this->refund($parts, $by),
                $command === 'limit'                    => $this->limit($parts),
                $command === 'soldout'                  => $this->setAvailability($parts, false),
                $command === 'available'                => $this->setAvailability($parts, true),
                $command === 'today'                    => $this->today(),
                $command === 'debtors'                  => $this->debtors(),
                default                                 => "Unknown staff command \"!{$command}\". Send !help for the list.",
            };
        } catch (DomainException $e) {
            return $e->getMessage();
        }
    }

    /* ------------------------------------------------------------------ */
    /* Orders                                                              */
    /* ------------------------------------------------------------------ */

    private function help(): string
    {
        return implode("\n", [
            '*Staff commands*',
            '',
            '!orders - active orders',
            '!order <no> - order details',
            '!confirm <no>   !preparing <no>   !ready <no>',
            '!ontheway <no> - delivery orders only',
            '!done <no> - delivered or collected',
            '!cancel <no> - cancel and reverse the charge',
            '',
            '!cash <no> [amount] - cash received',
            '!mpesa <no> <code> [amount] - M-Pesa received',
            '!pay <no> [phone] - send the customer an M-Pesa payment request',
            '',
            '!balance <phone> - customer account',
            '!debt <phone> <amount> [note] - add an old debt',
            '!credit <phone> <amount> [note] - give credit',
            '!refund <phone> <amount> [method] [ref] - money paid back',
            '!limit <phone> <amount> - set account limit',
            '',
            '!soldout <item>   !available <item>',
            '!today - todays sales and payments',
            '!debtors - who owes money',
        ]);
    }

    private function orders(): string
    {
        $orders = Order::with('user')->whereIn('status', self::ACTIVE)->latest('id')->limit(15)->get();

        if ($orders->isEmpty()) {
            return 'No active orders right now.';
        }

        $lines = ['*Active orders*', ''];

        foreach ($orders as $order) {
            $lines[] = "{$order->id} | {$order->reference} | " . ($order->user->name ?: $order->user->phone_number)
                . ' | ' . Money::format((int) $order->total)
                . ' | ' . Order::STATUS_LABELS[$order->status]
                . ' | ' . ($order->fulfillment ?: '-');
        }

        array_push($lines, '', 'Send !order <no> for details, for example !order ' . $orders->first()->id . '.');

        return implode("\n", $lines);
    }

    private function orderDetails(array $parts): string
    {
        $order = $this->findOrder($parts[0] ?? null);
        $paid  = $order->amountPaid();

        $lines = [
            "*{$order->reference}* - " . Order::STATUS_LABELS[$order->status],
            'Customer: ' . ($order->user->name ?: 'Guest') . " ({$order->user->phone_number})",
            '',
        ];

        foreach ($order->items as $line) {
            $lines[] = "{$line->quantity} x {$line->name} - " . Money::format((int) $line->line_total);
        }

        array_push(
            $lines,
            '',
            'Total: ' . Money::format((int) $order->total),
            $order->fulfillment === 'delivery' ? "Delivery to: {$order->delivery_address}" : 'Pickup',
            'Payment method: ' . ucfirst((string) $order->payment_method),
            'Paid so far: ' . Money::format($paid),
            'Unpaid for this order: ' . Money::format(max(0, (int) $order->total - $paid))
        );

        return implode("\n", $lines);
    }

    private function changeStatus(string $target, array $parts, string $by): string
    {
        $order  = $this->findOrder($parts[0] ?? null);
        $result = $this->statuses->transition($order, $target, $by);
        $done   = $result['order'];

        $lines = [
            "{$done->reference} is now " . Order::STATUS_LABELS[$done->status] . '.',
            $this->notifyNote($result['notified'], $done),
        ];

        if ($target === Order::STATUS_COMPLETED) {
            $unpaid = max(0, (int) $done->total - $done->amountPaid());

            if ($unpaid > 0) {
                $lines[] = 'Note: ' . Money::format($unpaid) . " is still unpaid. Send !cash {$done->id} or !mpesa {$done->id} <code> when it is paid.";
            }
        }

        if ($target === Order::STATUS_CANCELLED) {
            $balance = $this->ledger->balance($done->user);

            if ($balance < 0) {
                $lines[] = 'The customer now has a credit of ' . Money::format(abs($balance)) . '. Use !refund <phone> <amount> if you pay it back.';
            }
        }

        return implode("\n", array_filter($lines));
    }

    /* ------------------------------------------------------------------ */
    /* Payments and customer accounts                                      */
    /* ------------------------------------------------------------------ */

    private function cash(array $parts, string $by): string
    {
        $order  = $this->findOrder($parts[0] ?? null);
        $amount = isset($parts[1]) ? $this->amount($parts[1]) : null;

        return $this->paymentReply($this->payments->record($order, $amount, 'cash', null, $by), $order, 'Cash');
    }

    private function mpesa(array $parts, string $by): string
    {
        $order = $this->findOrder($parts[0] ?? null);
        $code  = strtoupper((string) ($parts[1] ?? ''));

        if (! preg_match('/^[A-Z0-9]{8,12}$/', $code)) {
            throw new DomainException('That does not look like an M-Pesa code. Use: !mpesa <order no> <code> [amount], for example !mpesa 12 QGH7ABCD12');
        }

        $amount = isset($parts[2]) ? $this->amount($parts[2]) : null;

        return $this->paymentReply($this->payments->record($order, $amount, 'mpesa', $code, $by), $order, 'M-Pesa');
    }

    private function pay(array $parts): string
    {
        $order = $this->findOrder($parts[0] ?? null);

        if (! $this->mpesaPayments->enabled()) {
            throw new DomainException('M-Pesa online payments are not switched on yet. See MPESA-SETUP.md.');
        }

        $due = min((int) $order->total - $order->amountPaid(), max(0, $this->ledger->balance($order->user)));

        if ($due < 1) {
            throw new DomainException("{$order->reference} has nothing left to pay.");
        }

        try {
            $payment = $this->mpesaPayments->request($order, $due, $parts[1] ?? null);
        } catch (MpesaException $e) {
            throw new DomainException('Safaricom could not send the request: ' . $e->getMessage());
        }

        return 'Payment request of ' . Money::format($due) . " sent to {$this->localPhone($payment->phone)} for {$order->reference}. The customer is told automatically when it is paid.";
    }

    private function localPhone(string $phone): string
    {
        return Phone::local($phone);
    }

    private function paymentReply(array $result, Order $order, string $label): string
    {
        $balance = 'Customer balance: ' . $this->ledger->balanceWords($result['balance']) . '.';

        if (! $result['created']) {
            return 'That payment was already recorded, so nothing changed. ' . $balance;
        }

        return implode("\n", array_filter([
            "Recorded {$label} payment of " . Money::format($result['amount']) . " for {$order->reference}.",
            $balance,
            $this->notifyNote($result['notified'], $order),
        ]));
    }

    private function balance(array $parts): string
    {
        $customer = $this->findCustomer($parts[0] ?? null);
        $balance  = $this->ledger->balance($customer);

        $lines = [
            '*' . ($customer->name ?: 'Guest') . "* ({$customer->phone_number})",
            'Balance: ' . $this->ledger->balanceWords($balance),
            'Account limit: ' . Money::format((int) $customer->credit_limit),
        ];

        $recent = $this->ledger->statement($customer, 5);

        if ($recent->isNotEmpty()) {
            $lines[] = '';
            $lines[] = 'Latest activity:';

            foreach ($recent as $row) {
                $entry   = $row['entry'];
                $date    = $entry->created_at->timezone(config('restaurant.timezone'))->format('j M');
                $amount  = $entry->amount > 0 ? '+' . Money::format($entry->amount) : Money::format($entry->amount);
                $lines[] = "{$date} - {$entry->description}: {$amount} (balance " . Money::format($row['balance_after']) . ')';
            }
        }

        return implode("\n", $lines);
    }

    private function debt(array $parts, string $by): string
    {
        $customer = $this->findCustomer($parts[0] ?? null);
        $amount   = $this->amount($parts[1] ?? null);
        $note     = trim(implode(' ', array_slice($parts, 2))) ?: 'Opening balance';

        $this->ledger->adjust($customer, $amount, $note, $by);

        return 'Added ' . Money::format($amount) . ' owed by ' . ($customer->name ?: $customer->phone_number)
            . '. Balance: ' . $this->ledger->balanceWords($this->ledger->balance($customer)) . '.';
    }

    private function credit(array $parts, string $by): string
    {
        $customer = $this->findCustomer($parts[0] ?? null);
        $amount   = $this->amount($parts[1] ?? null);
        $note     = trim(implode(' ', array_slice($parts, 2))) ?: 'Credit given';

        $this->ledger->addCredit($customer, $amount, $note, $by);

        return 'Gave ' . Money::format($amount) . ' credit to ' . ($customer->name ?: $customer->phone_number)
            . '. Balance: ' . $this->ledger->balanceWords($this->ledger->balance($customer)) . '.';
    }

    private function refund(array $parts, string $by): string
    {
        $customer  = $this->findCustomer($parts[0] ?? null);
        $amount    = $this->amount($parts[1] ?? null);
        $method    = strtolower($parts[2] ?? 'cash');
        $reference = isset($parts[3]) ? strtoupper($parts[3]) : null;

        $this->ledger->recordPayout($customer, $amount, $method, $reference, $by);

        return 'Recorded a refund of ' . Money::format($amount) . ' paid to ' . ($customer->name ?: $customer->phone_number)
            . '. Balance: ' . $this->ledger->balanceWords($this->ledger->balance($customer)) . '.';
    }

    private function limit(array $parts): string
    {
        $customer = $this->findCustomer($parts[0] ?? null);
        $amount   = $this->amountOrZero($parts[1] ?? null);

        $customer->update(['credit_limit' => $amount]);

        return ($customer->name ?: $customer->phone_number) . ' may now owe up to ' . Money::format($amount) . ' on their account.';
    }

    /* ------------------------------------------------------------------ */
    /* Menu and reports                                                    */
    /* ------------------------------------------------------------------ */

    private function setAvailability(array $parts, bool $available): string
    {
        $term = trim(implode(' ', $parts));

        if ($term === '') {
            throw new DomainException('Tell me which item, for example: !soldout burger');
        }

        $matches = MenuItem::where('name', 'like', "%{$term}%")->orderBy('name')->get();

        if ($matches->isEmpty()) {
            throw new DomainException("I could not find a menu item matching \"{$term}\".");
        }

        if ($matches->count() > 1) {
            throw new DomainException('Please be more specific. Matches: ' . $matches->pluck('name')->implode(', ') . '.');
        }

        $item = $matches->first();
        $item->update(['is_available' => $available]);

        return $available ? "{$item->name} is available again." : "{$item->name} is now sold out. Customers cannot order it until you send !available {$term}.";
    }

    private function today(): string
    {
        $timezone = config('restaurant.timezone');
        $start    = now($timezone)->startOfDay()->setTimezone(config('app.timezone'));

        $orders = Order::whereIn('status', Order::COUNTED_STATUSES)->where('placed_at', '>=', $start)->get();

        $payments = LedgerEntry::where('type', LedgerEntry::TYPE_PAYMENT)
            ->where('created_at', '>=', $start)
            ->get()
            ->groupBy(fn ($entry) => $entry->method ?: 'other')
            ->map(fn ($group) => -$group->sum('amount'));

        $received = $payments->sum();
        $detail   = $payments->map(fn ($sum, $method) => ($method === 'mpesa' ? 'M-Pesa' : ucfirst((string) $method)) . ' ' . Money::format((int) $sum))->implode(', ');

        return implode("\n", [
            '*Today (' . now($timezone)->format('j M') . ')*',
            'Orders: ' . $orders->count(),
            'Sales: ' . Money::format((int) $orders->sum('total')),
            'Payments received: ' . Money::format((int) $received) . ($detail !== '' ? " ({$detail})" : ''),
            'Total owed by customers: ' . Money::format($this->ledger->totalOutstanding()),
        ]);
    }

    private function debtors(): string
    {
        $rows = $this->ledger->debtors(10);

        if ($rows->isEmpty()) {
            return 'No customer owes anything right now.';
        }

        $users = WhatsAppUser::whereIn('id', $rows->pluck('whats_app_user_id')->all())->get()->keyBy('id');
        $lines = ['*Customers who owe money*', ''];

        foreach ($rows as $row) {
            $user    = $users[$row->whats_app_user_id] ?? null;
            $lines[] = ($user?->name ?: 'Guest') . ' (' . ($user?->phone_number ?? '?') . '): ' . Money::format((int) $row->balance);
        }

        $lines[] = '';
        $lines[] = 'Total: ' . Money::format($this->ledger->totalOutstanding());

        return implode("\n", $lines);
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    private function findOrder(?string $reference): Order
    {
        if ($reference === null || ! preg_match('/(\d+)/', $reference, $match)) {
            throw new DomainException('Please give the order number, for example: !order 12');
        }

        $order = Order::with(['user', 'items'])
            ->whereKey((int) $match[1])
            ->where('status', '!=', Order::STATUS_DRAFT)
            ->first();

        if (! $order) {
            throw new DomainException("I could not find order {$reference}.");
        }

        return $order;
    }

    private function findCustomer(?string $phone): WhatsAppUser
    {
        $normalized = $phone !== null ? Phone::normalize($phone) : '';
        $customer   = $normalized !== '' ? WhatsAppUser::where('phone_number', $normalized)->first() : null;

        if (! $customer) {
            throw new DomainException('I could not find a customer with that number. Use a format like 0712345678 or 254712345678. They must have messaged the bot at least once.');
        }

        return $customer;
    }

    private function amount(?string $value): int
    {
        $clean = str_replace(',', '', (string) $value);

        if ($clean === '' || ! ctype_digit($clean) || (int) $clean < 1) {
            throw new DomainException('Please give a whole number of shillings, for example 500.');
        }

        return (int) $clean;
    }

    private function amountOrZero(?string $value): int
    {
        $clean = str_replace(',', '', (string) $value);

        if ($clean === '' || ! ctype_digit($clean)) {
            throw new DomainException('Please give a whole number of shillings, for example 2000 (or 0 to switch account orders off).');
        }

        return (int) $clean;
    }

    private function notifyNote(string $notified, Order $order): string
    {
        return match ($notified) {
            'sent'           => 'Customer notified on WhatsApp.',
            'not_sent'       => 'Customer message skipped (WhatsApp sending is switched off).',
            'failed'         => 'WhatsApp could not deliver the message to the customer.',
            'outside_window' => 'The customer has not messaged in the last 24 hours, so I could not message them. Please call ' . $order->user->phone_number . '.',
            default          => '',
        };
    }
}

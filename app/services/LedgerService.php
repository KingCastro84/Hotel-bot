<?php

namespace App\Services;

use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\WhatsAppUser;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only place that writes money movements for a customer.
 *
 * Sign convention (whole KES):
 *   balance > 0  the customer owes the restaurant
 *   balance < 0  the restaurant owes the customer (credit or overpayment)
 *   balance = 0  settled
 */
class LedgerService
{
    public function balance(WhatsAppUser $user): int
    {
        return (int) LedgerEntry::where('whats_app_user_id', $user->id)->sum('amount');
    }

    /** Record what an order costs. Safe to call twice: one charge per order. */
    public function chargeOrder(Order $order): LedgerEntry
    {
        return LedgerEntry::firstOrCreate(
            ['order_id' => $order->id, 'type' => LedgerEntry::TYPE_CHARGE],
            [
                'whats_app_user_id' => $order->whats_app_user_id,
                'amount'            => (int) $order->total,
                'description'       => "Order {$order->reference}",
                'created_by'        => 'bot',
            ]
        );
    }

    /**
     * Record money received from the customer. A repeated call with the same
     * reference (for example an M-Pesa receipt) returns the original entry.
     */
    public function recordPayment(
        WhatsAppUser $user,
        int $amount,
        string $method,
        ?string $reference = null,
        ?Order $order = null,
        string $createdBy = 'system'
    ): LedgerEntry {
        $this->assertPositive($amount);

        return $this->createUnique($reference, [
            'whats_app_user_id' => $user->id,
            'order_id'          => $order?->id,
            'type'              => LedgerEntry::TYPE_PAYMENT,
            'amount'            => -$amount,
            'method'            => $method,
            'reference'         => $reference,
            'description'       => $order ? "Payment for {$order->reference}" : 'Payment received',
            'created_by'        => $createdBy,
        ]);
    }

    /** Grant the customer credit (goodwill, cancelled order, refund owed). */
    public function addCredit(WhatsAppUser $user, int $amount, string $description, string $createdBy = 'admin'): LedgerEntry
    {
        $this->assertPositive($amount);

        return LedgerEntry::create([
            'whats_app_user_id' => $user->id,
            'type'              => LedgerEntry::TYPE_CREDIT,
            'amount'            => -$amount,
            'description'       => $description,
            'created_by'        => $createdBy,
        ]);
    }

    /** Record money we paid back to the customer, reducing what we owe them. */
    public function recordPayout(
        WhatsAppUser $user,
        int $amount,
        string $method,
        ?string $reference = null,
        string $createdBy = 'admin'
    ): LedgerEntry {
        $this->assertPositive($amount);

        return $this->createUnique($reference, [
            'whats_app_user_id' => $user->id,
            'type'              => LedgerEntry::TYPE_PAYOUT,
            'amount'            => $amount,
            'method'            => $method,
            'reference'         => $reference,
            'description'       => 'Refund paid to customer',
            'created_by'        => $createdBy,
        ]);
    }

    /** Manual correction. Positive increases what the customer owes, negative reduces it. */
    public function adjust(WhatsAppUser $user, int $signedAmount, string $description, string $createdBy = 'admin'): LedgerEntry
    {
        if ($signedAmount === 0) {
            throw new InvalidArgumentException('An adjustment must not be zero.');
        }

        return LedgerEntry::create([
            'whats_app_user_id' => $user->id,
            'type'              => LedgerEntry::TYPE_ADJUSTMENT,
            'amount'            => $signedAmount,
            'description'       => $description,
            'created_by'        => $createdBy,
        ]);
    }

    /**
     * Latest entries, newest first, each with the running balance after it.
     *
     * @return Collection<int, array{entry: LedgerEntry, balance_after: int}>
     */
    public function statement(WhatsAppUser $user, int $limit = 10): Collection
    {
        $entries = LedgerEntry::where('whats_app_user_id', $user->id)
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $running = $this->balance($user);
        $rows    = collect();

        foreach ($entries as $entry) {
            $rows->push(['entry' => $entry, 'balance_after' => $running]);
            $running -= $entry->amount;
        }

        return $rows;
    }

    /** Undo the charge of a cancelled order. Safe to call twice: one reversal per order. */
    public function reverseOrderCharge(Order $order, string $createdBy = 'system'): ?LedgerEntry
    {
        $charge = LedgerEntry::where('order_id', $order->id)->where('type', LedgerEntry::TYPE_CHARGE)->first();

        if (! $charge) {
            return null;
        }

        return LedgerEntry::firstOrCreate(
            ['order_id' => $order->id, 'type' => LedgerEntry::TYPE_REVERSAL],
            [
                'whats_app_user_id' => $order->whats_app_user_id,
                'amount'            => -$charge->amount,
                'description'       => "Cancelled {$order->reference}",
                'created_by'        => $createdBy,
            ]
        );
    }

    /**
     * Customers who owe money, biggest debt first.
     *
     * @return Collection<int, object{whats_app_user_id: int, balance: int}>
     */
    public function debtors(int $limit = 10): Collection
    {
        return DB::table('ledger_entries')
            ->selectRaw('whats_app_user_id, SUM(amount) as balance')
            ->groupBy('whats_app_user_id')
            ->havingRaw('SUM(amount) > 0')
            ->orderByDesc('balance')
            ->limit($limit)
            ->get();
    }

    /** Total shillings customers currently owe the restaurant. */
    public function totalOutstanding(): int
    {
        $owing = DB::table('ledger_entries')
            ->selectRaw('SUM(amount) as bal')
            ->groupBy('whats_app_user_id')
            ->havingRaw('SUM(amount) > 0');

        return (int) DB::query()->fromSub($owing, 'owing')->sum('bal');
    }

    /** Short account summary for staff, for example "KES 500 owed". */
    public function balanceWords(int $balance): string
    {
        if ($balance > 0) {
            return Money::format($balance) . ' owed';
        }

        if ($balance < 0) {
            return Money::format(abs($balance)) . ' credit';
        }

        return 'settled';
    }

    /** Plain-language account status for the customer. */
    public function describe(int $balance): string
    {
        if ($balance > 0) {
            return 'You currently owe ' . Money::format($balance) . '.';
        }

        if ($balance < 0) {
            return 'You have a credit of ' . Money::format(abs($balance)) . ' with us. It can be used on your next order.';
        }

        return 'Your account is fully settled.';
    }

    /** May this customer put an order of this size on their account? */
    public function canUseAccount(WhatsAppUser $user, int $orderTotal): bool
    {
        return ($this->balance($user) + $orderTotal) <= (int) $user->credit_limit;
    }

    private function assertPositive(int $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Amount must be a positive number of shillings.');
        }
    }

    private function createUnique(?string $reference, array $attributes): LedgerEntry
    {
        if ($reference !== null) {
            $existing = LedgerEntry::where('reference', $reference)->first();
            if ($existing) {
                return $existing;
            }
        }

        try {
            return LedgerEntry::create($attributes);
        } catch (UniqueConstraintViolationException $e) {
            if ($reference === null) {
                throw $e;
            }

            return LedgerEntry::where('reference', $reference)->firstOrFail();
        }
    }
}

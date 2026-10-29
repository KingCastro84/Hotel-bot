<?php

namespace Tests\Feature;

use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\WhatsAppUser;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class LedgerServiceTest extends TestCase
{
    use RefreshDatabase;

    private LedgerService $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ledger = new LedgerService();
    }

    private function customer(int $creditLimit = 0): WhatsAppUser
    {
        return WhatsAppUser::create([
            'phone_number'  => '2547' . random_int(10000000, 99999999),
            'name'          => 'Amina',
            'current_state' => 'MAIN_MENU',
            'credit_limit'  => $creditLimit,
        ]);
    }

    private function order(WhatsAppUser $user, int $total): Order
    {
        return Order::create([
            'whats_app_user_id' => $user->id,
            'status'            => Order::STATUS_PLACED,
            'subtotal'          => $total,
            'total'             => $total,
            'placed_at'         => now(),
        ]);
    }

    public function test_new_customer_is_settled(): void
    {
        $user = $this->customer();

        $this->assertSame(0, $this->ledger->balance($user));
        $this->assertSame('Your account is fully settled.', $this->ledger->describe(0));
    }

    public function test_charge_then_full_payment_settles_the_account(): void
    {
        $user  = $this->customer();
        $order = $this->order($user, 650);

        $this->ledger->chargeOrder($order);
        $this->assertSame(650, $this->ledger->balance($user));

        $this->ledger->recordPayment($user, 650, 'mpesa', 'QWE123', $order);
        $this->assertSame(0, $this->ledger->balance($user));
        $this->assertSame(650, $order->amountPaid());
    }

    public function test_an_order_is_charged_only_once(): void
    {
        $user  = $this->customer();
        $order = $this->order($user, 400);

        $this->ledger->chargeOrder($order);
        $this->ledger->chargeOrder($order);

        $this->assertSame(400, $this->ledger->balance($user));
        $this->assertSame(1, LedgerEntry::count());
    }

    public function test_payment_with_the_same_reference_is_recorded_once(): void
    {
        $user = $this->customer();

        $first  = $this->ledger->recordPayment($user, 300, 'mpesa', 'ABC999');
        $second = $this->ledger->recordPayment($user, 300, 'mpesa', 'ABC999');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(-300, $this->ledger->balance($user));
    }

    public function test_overpayment_becomes_credit_owed_to_the_customer(): void
    {
        $user  = $this->customer();
        $order = $this->order($user, 500);

        $this->ledger->chargeOrder($order);
        $this->ledger->recordPayment($user, 800, 'mpesa', 'OVER1', $order);

        $balance = $this->ledger->balance($user);

        $this->assertSame(-300, $balance);
        $this->assertStringContainsString('credit of KES 300', $this->ledger->describe($balance));
    }

    public function test_refund_payout_reduces_what_we_owe(): void
    {
        $user = $this->customer();

        $this->ledger->addCredit($user, 500, 'Order cancelled');
        $this->assertSame(-500, $this->ledger->balance($user));

        $this->ledger->recordPayout($user, 500, 'mpesa', 'REF1');
        $this->assertSame(0, $this->ledger->balance($user));
    }

    public function test_customer_owing_money_is_described_clearly(): void
    {
        $this->assertSame('You currently owe KES 1,250.', $this->ledger->describe(1250));
    }

    public function test_account_ordering_respects_the_credit_limit(): void
    {
        $user = $this->customer(creditLimit: 1000);
        $this->ledger->chargeOrder($this->order($user, 600));

        $this->assertTrue($this->ledger->canUseAccount($user, 400));
        $this->assertFalse($this->ledger->canUseAccount($user, 401));
    }

    public function test_customer_with_no_credit_limit_cannot_order_on_account(): void
    {
        $user = $this->customer();

        $this->assertFalse($this->ledger->canUseAccount($user, 100));
    }

    public function test_statement_shows_running_balance_newest_first(): void
    {
        $user  = $this->customer();
        $order = $this->order($user, 500);

        $this->ledger->chargeOrder($order);
        $this->ledger->recordPayment($user, 200, 'cash', null, $order);

        $statement = $this->ledger->statement($user);

        $this->assertCount(2, $statement);
        $this->assertSame(LedgerEntry::TYPE_PAYMENT, $statement[0]['entry']->type);
        $this->assertSame(300, $statement[0]['balance_after']);
        $this->assertSame(500, $statement[1]['balance_after']);
    }

    public function test_ledger_entries_cannot_be_edited_or_deleted(): void
    {
        $user  = $this->customer();
        $entry = $this->ledger->addCredit($user, 100, 'Goodwill');

        try {
            $entry->update(['amount' => -999]);
            $this->fail('Editing a ledger entry should not be allowed.');
        } catch (LogicException $e) {
            $this->assertSame('Ledger entries are immutable.', $e->getMessage());
        }

        $this->expectException(LogicException::class);
        $entry->delete();
    }

    public function test_zero_or_negative_amounts_are_rejected(): void
    {
        $user = $this->customer();

        $this->expectException(InvalidArgumentException::class);
        $this->ledger->recordPayment($user, 0, 'cash');
    }
}

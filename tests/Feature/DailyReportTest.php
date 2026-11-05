<?php

namespace Tests\Feature;

use App\Mail\DailyReportMail;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\WhatsAppUser;
use App\Services\LedgerService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DailyReportTest extends TestCase
{
    use RefreshDatabase;

    private LedgerService $ledger;
    private WhatsAppUser $customer;
    private WhatsAppUser $staff;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'restaurant.name'          => 'Test Kitchen',
            'restaurant.timezone'      => 'Africa/Nairobi',
            'restaurant.delivery_fee'  => 100,
            'restaurant.staff_numbers' => ['254711111111'],
            'restaurant.report_email'  => 'owner@example.com',
            'services.whatsapp.send_enabled'    => true,
            'services.whatsapp.access_token'    => 'test-token',
            'services.whatsapp.phone_number_id' => '999',
        ]);

        $this->ledger   = app(LedgerService::class);
        $this->customer = $this->person('254722222222', 'Amina');
        $this->staff    = $this->person('254711111111', 'Owner');

        $this->buildTheDay();
    }

    private function person(string $phone, string $name): WhatsAppUser
    {
        return WhatsAppUser::create(['phone_number' => $phone, 'name' => $name, 'current_state' => 'MAIN_MENU', 'last_active_at' => now()]);
    }

    private function order(string $fulfillment, int $quantity, string $status, $placedAt = null): Order
    {
        $order = Order::create([
            'whats_app_user_id' => $this->customer->id,
            'status'            => $status,
            'fulfillment'       => $fulfillment,
            'payment_method'    => 'cash',
            'placed_at'         => $placedAt ?? now(),
        ]);

        OrderItem::create(['order_id' => $order->id, 'name' => 'Beef Burger', 'unit_price' => 500, 'quantity' => $quantity]);
        $order->recalculateTotals();
        $this->ledger->chargeOrder($order->fresh());

        return $order->fresh();
    }

    /**
     * Today: a delivery order (2 burgers, KES 1,100), a pickup order (1 burger, KES 500), one cancelled order,
     * KES 500 cash and KES 300 M-Pesa received. Two days ago: a pickup order of 4 burgers and a KES 200 payment.
     */
    private function buildTheDay(): void
    {
        $delivery = $this->order('delivery', 2, Order::STATUS_COMPLETED);
        $this->order('pickup', 1, Order::STATUS_PLACED);

        $cancelled = $this->order('pickup', 1, Order::STATUS_CANCELLED);
        $this->ledger->reverseOrderCharge($cancelled);

        $this->order('pickup', 4, Order::STATUS_COMPLETED, now()->subDays(2));

        $old = $this->ledger->recordPayment($this->customer, 200, 'cash');
        DB::table('ledger_entries')->where('id', $old->id)->update(['created_at' => now()->subDays(2)]);

        $this->ledger->recordPayment($this->customer, 500, 'cash', null, $delivery);
        $this->ledger->recordPayment($this->customer, 300, 'mpesa', 'RCPT000001', $delivery);
    }

    /**
     * The report is printed as one block of text, so read the whole output and look for each line in it
     * (expectsOutputToContain pairs each expectation with a separate printed line).
     */
    private function reportFor(array $options): string
    {
        $this->assertSame(0, Artisan::call('report:daily', $options + ['--no-send' => true]));

        return Artisan::output();
    }

    public function test_the_report_adds_up_the_days_sales_payments_and_debts(): void
    {
        $owed   = $this->ledger->totalOutstanding();
        $output = $this->reportFor([]);

        foreach ([
            'Orders: 2 (1 delivery, 1 pickup)',
            'Sales: KES 1,600',
            'Cancelled: 1',
            '1. Beef Burger - 3 sold (KES 1,500)',
            'Payments received: KES 800 (Cash KES 500, M-Pesa KES 300)',
            'New customers: 2',
            'Owed by customers: ' . Money::format($owed),
            'Biggest debts: Amina ' . Money::format($owed),
        ] as $expected) {
            $this->assertStringContainsString($expected, $output);
        }

        $this->assertGreaterThan(0, $owed);
    }

    public function test_a_day_with_no_activity_reports_zeros(): void
    {
        $output = $this->reportFor(['--date' => '2020-01-15']);

        foreach ([
            'Daily report - 15 Jan 2020',
            'Orders: 0 (0 delivery, 0 pickup)',
            'Sales: KES 0',
            'Cancelled: 0',
            'Payments received: KES 0',
        ] as $expected) {
            $this->assertStringContainsString($expected, $output);
        }

        $this->assertStringNotContainsString('Top sellers', $output);
    }

    public function test_no_send_only_prints(): void
    {
        Mail::fake();
        Http::fake();

        $this->artisan('report:daily', ['--no-send' => true])->assertExitCode(0);

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_the_report_is_emailed_and_sent_to_staff_on_whatsapp(): void
    {
        Mail::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.R1']]], 200)]);

        $this->artisan('report:daily')
            ->expectsOutputToContain('Emailed to owner@example.com.')
            ->assertExitCode(0);

        Mail::assertSent(DailyReportMail::class, fn (DailyReportMail $mail) => $mail->hasTo('owner@example.com')
            && str_contains($mail->body, 'Orders: 2')
            && str_contains($mail->envelope()->subject, 'Test Kitchen - daily report'));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com')
            && $request['to'] === '254711111111'
            && str_contains($request['text']['body'], 'Daily report'));
    }

    public function test_without_an_email_address_only_whatsapp_is_used(): void
    {
        config(['restaurant.report_email' => null]);
        Mail::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.R2']]], 200)]);

        $this->artisan('report:daily')
            ->expectsOutputToContain('No RESTAURANT_REPORT_EMAIL is set')
            ->assertExitCode(0);

        Mail::assertNothingSent();
        Http::assertSentCount(1);
    }

    public function test_staff_who_have_been_silent_for_a_day_do_not_get_the_whatsapp_copy(): void
    {
        $this->staff->update(['last_active_at' => now()->subDays(3)]);
        Mail::fake();
        Http::fake();

        $this->artisan('report:daily')->assertExitCode(0);

        Http::assertNothingSent();
        Mail::assertSent(DailyReportMail::class);
    }

    public function test_a_bad_date_is_refused(): void
    {
        $this->artisan('report:daily', ['--date' => 'yesterday', '--no-send' => true])
            ->expectsOutputToContain('Use a date like 2026-11-03.')
            ->assertExitCode(1);

        $this->artisan('report:daily', ['--date' => '2026-02-30', '--no-send' => true])
            ->expectsOutputToContain('Use a date like 2026-11-03.')
            ->assertExitCode(1);
    }

    public function test_the_report_is_scheduled_for_closing_time(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('report:daily')
            ->assertExitCode(0);
    }
}

<?php

namespace App\Services;

use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\WhatsAppUser;
use App\Support\Money;
use Carbon\CarbonInterface;

/** The owner's end-of-day numbers: what sold, what was paid, and who still owes. */
class ReportService
{
    public function __construct(private LedgerService $ledger)
    {
    }

    /**
     * @param CarbonInterface $day any moment on the day to report, in the restaurant timezone
     *
     * @return array<string, mixed>
     */
    public function daily(CarbonInterface $day): array
    {
        $timezone = config('restaurant.timezone');
        $start    = $day->copy()->setTimezone($timezone)->startOfDay()->setTimezone(config('app.timezone'));
        $end      = $start->copy()->addDay();

        $orders = Order::whereIn('status', Order::COUNTED_STATUSES)
            ->where('placed_at', '>=', $start)->where('placed_at', '<', $end)
            ->get();

        $cancelled = Order::where('status', Order::STATUS_CANCELLED)
            ->where('placed_at', '>=', $start)->where('placed_at', '<', $end)
            ->count();

        $topItems = $orders->isEmpty() ? collect() : OrderItem::whereIn('order_id', $orders->pluck('id'))
            ->selectRaw('name, SUM(quantity) as quantity, SUM(line_total) as revenue')
            ->groupBy('name')
            ->orderByDesc('quantity')
            ->orderBy('name')
            ->limit(5)
            ->get();

        $payments = LedgerEntry::where('type', LedgerEntry::TYPE_PAYMENT)
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->orderBy('id')
            ->get()
            ->groupBy(fn ($entry) => $entry->method ?: 'other')
            ->map(fn ($group) => -(int) $group->sum('amount'));

        $debtors = $this->ledger->debtors(3);
        $names   = WhatsAppUser::whereIn('id', $debtors->pluck('whats_app_user_id')->all())->get()->keyBy('id');

        return [
            'date'          => $day->copy()->setTimezone($timezone),
            'orders'        => $orders->count(),
            'delivery'      => $orders->where('fulfillment', 'delivery')->count(),
            'pickup'        => $orders->where('fulfillment', 'pickup')->count(),
            'sales'         => (int) $orders->sum('total'),
            'cancelled'     => $cancelled,
            'top_items'     => $topItems->map(fn ($row) => [
                'name'     => $row->name,
                'quantity' => (int) $row->quantity,
                'revenue'  => (int) $row->revenue,
            ])->all(),
            'payments'      => $payments->all(),
            'new_customers' => WhatsAppUser::where('created_at', '>=', $start)->where('created_at', '<', $end)->count(),
            'outstanding'   => $this->ledger->totalOutstanding(),
            'debtors'       => $debtors->map(fn ($row) => [
                'name'    => ($names[$row->whats_app_user_id]->name ?? null) ?: 'Guest',
                'balance' => (int) $row->balance,
            ])->all(),
        ];
    }

    public function format(array $report): string
    {
        $lines = [
            '*Daily report - ' . $report['date']->format('j M Y') . '* (' . config('restaurant.name') . ')',
            "Orders: {$report['orders']} ({$report['delivery']} delivery, {$report['pickup']} pickup)",
            'Sales: ' . Money::format($report['sales']),
            "Cancelled: {$report['cancelled']}",
        ];

        if ($report['top_items'] !== []) {
            $lines[] = '';
            $lines[] = 'Top sellers:';

            foreach ($report['top_items'] as $index => $item) {
                $lines[] = ($index + 1) . ". {$item['name']} - {$item['quantity']} sold (" . Money::format($item['revenue']) . ')';
            }
        }

        $received = array_sum($report['payments']);
        $detail   = [];

        foreach ($report['payments'] as $method => $amount) {
            $detail[] = ($method === 'mpesa' ? 'M-Pesa' : ucfirst((string) $method)) . ' ' . Money::format($amount);
        }

        $lines[] = '';
        $lines[] = 'Payments received: ' . Money::format($received) . ($detail !== [] ? ' (' . implode(', ', $detail) . ')' : '');
        $lines[] = "New customers: {$report['new_customers']}";
        $lines[] = '';
        $lines[] = 'Owed by customers: ' . Money::format($report['outstanding']);

        if ($report['debtors'] !== []) {
            $lines[] = 'Biggest debts: ' . implode('; ', array_map(
                fn ($debtor) => $debtor['name'] . ' ' . Money::format($debtor['balance']),
                $report['debtors']
            ));
        }

        return implode("\n", $lines);
    }
}

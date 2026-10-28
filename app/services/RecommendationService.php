<?php

namespace App\Services;

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\WhatsAppUser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rule-based food recommendations. Works from day one (new customers get
 * popular items for the time of day) and gets more personal with every order.
 */
class RecommendationService
{
    private const COUNTED_ORDER_STATUSES = ['completed', 'delivered'];

    /**
     * Personal picks for the customer.
     *
     * @return Collection<int, array{item: MenuItem, score: float, reason: string}>
     */
    public function forCustomer(WhatsAppUser $user, int $limit = 3, array $excludeItemIds = []): Collection
    {
        $candidates = $this->candidates($user, $excludeItemIds);

        if ($candidates->isEmpty()) {
            return collect();
        }

        $history    = $this->history($user);
        $popularity = $this->popularity();
        $affinity   = $this->categoryAffinity($history);
        $period     = $this->currentMealPeriod();

        $scored = $candidates->map(function (MenuItem $item) use ($history, $popularity, $affinity, $period) {
            $times      = (int) ($history[$item->id]->times ?? 0);
            $pop        = (float) ($popularity[$item->id] ?? 0.0);
            $mealMatch  = $period !== null && $item->hasTag($period);
            $catAffinity = (int) ($affinity[$item->menu_category_id] ?? 0);

            $score = min($times, 5) * 1.0
                + $pop * 1.5
                + ($mealMatch ? 1.0 : 0.0)
                + min($catAffinity, 5) * 0.3;

            return [
                'item'   => $item,
                'score'  => $score,
                'reason' => $this->reason($times, $mealMatch, $period, $pop, $catAffinity > 0, $item->category->name),
            ];
        })->sortByDesc('score')->values();

        return $this->pickDiverse($scored, $limit);
    }

    /**
     * Suggestions to add to a cart: what other customers ordered together with
     * these items, and a drink when the cart has none.
     *
     * @return Collection<int, array{item: MenuItem, score: float, reason: string}>
     */
    public function upsell(WhatsAppUser $user, array $cartItemIds, int $limit = 2): Collection
    {
        if (empty($cartItemIds)) {
            return collect();
        }

        $items = $this->candidates($user, $cartItemIds)->keyBy('id');
        $picks = collect();

        $together = DB::table('order_items as a')
            ->join('order_items as b', 'a.order_id', '=', 'b.order_id')
            ->join('orders as o', 'o.id', '=', 'a.order_id')
            ->whereIn('o.status', self::COUNTED_ORDER_STATUSES)
            ->whereIn('a.menu_item_id', $cartItemIds)
            ->whereNotNull('b.menu_item_id')
            ->whereNotIn('b.menu_item_id', $cartItemIds)
            ->groupBy('b.menu_item_id')
            ->selectRaw('b.menu_item_id as item_id, COUNT(DISTINCT a.order_id) as together')
            ->orderByDesc('together')
            ->limit($limit * 3)
            ->pluck('together', 'item_id');

        foreach ($together as $itemId => $count) {
            if ($picks->count() >= $limit) {
                break;
            }

            if ($items->has($itemId)) {
                $picks->push([
                    'item'   => $items[$itemId],
                    'score'  => (float) $count,
                    'reason' => 'Goes well with what is in your order',
                ]);
            }
        }

        $cartHasDrink = MenuItem::whereIn('id', $cartItemIds)->get()->contains(fn (MenuItem $i) => $i->hasTag('drink'));

        if ($picks->count() < $limit && ! $cartHasDrink) {
            $popularity = $this->popularity();
            $drinks = $items->filter(fn (MenuItem $i) => $i->hasTag('drink'))
                ->sortByDesc(fn (MenuItem $i) => $popularity[$i->id] ?? 0.0);

            foreach ($drinks as $drink) {
                if ($picks->count() >= $limit) {
                    break;
                }
                if (! $picks->contains(fn ($row) => $row['item']->id === $drink->id)) {
                    $picks->push(['item' => $drink, 'score' => 0.0, 'reason' => 'Add a drink to your order']);
                }
            }
        }

        return $picks->values();
    }

    /* ------------------------------------------------------------------ */

    /** Available items, respecting the customer's dietary requirements. */
    private function candidates(WhatsAppUser $user, array $excludeItemIds): Collection
    {
        $query = MenuItem::query()->available()->with('category')->orderBy('sort_order')->orderBy('id');

        if (! empty($excludeItemIds)) {
            $query->whereNotIn('id', $excludeItemIds);
        }

        $items       = $query->get();
        $preferences = $user->dietary_preferences ?? [];

        if (! empty($preferences)) {
            $items = $items->filter(
                fn (MenuItem $item) => collect($preferences)->every(fn ($tag) => $item->hasTag($tag))
            );
        }

        return $items->values();
    }

    /** What this customer has ordered before: times ordered per item. */
    private function history(WhatsAppUser $user): Collection
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.whats_app_user_id', $user->id)
            ->whereIn('orders.status', self::COUNTED_ORDER_STATUSES)
            ->whereNotNull('order_items.menu_item_id')
            ->groupBy('order_items.menu_item_id')
            ->selectRaw('order_items.menu_item_id as item_id, COUNT(DISTINCT order_items.order_id) as times')
            ->get()
            ->keyBy('item_id');
    }

    /** Item popularity over the last 30 days, scaled 0 to 1. */
    private function popularity(): array
    {
        $rows = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', self::COUNTED_ORDER_STATUSES)
            ->where('orders.placed_at', '>=', now()->subDays(30))
            ->whereNotNull('order_items.menu_item_id')
            ->groupBy('order_items.menu_item_id')
            ->selectRaw('order_items.menu_item_id as item_id, SUM(order_items.quantity) as qty')
            ->pluck('qty', 'item_id');

        $max = (float) ($rows->max() ?? 0);

        if ($max <= 0) {
            return [];
        }

        return $rows->map(fn ($qty) => (float) $qty / $max)->all();
    }

    /** How often the customer orders from each category. */
    private function categoryAffinity(Collection $history): array
    {
        if ($history->isEmpty()) {
            return [];
        }

        $categories = MenuItem::whereIn('id', $history->keys()->all())->pluck('menu_category_id', 'id');
        $affinity   = [];

        foreach ($history as $itemId => $row) {
            $categoryId = $categories[$itemId] ?? null;

            if ($categoryId !== null) {
                $affinity[$categoryId] = ($affinity[$categoryId] ?? 0) + (int) $row->times;
            }
        }

        return $affinity;
    }

    private function currentMealPeriod(): ?string
    {
        $hour = (int) now(config('restaurant.timezone'))->format('G');

        foreach (config('restaurant.meal_periods', []) as $name => [$start, $end]) {
            if ($hour >= $start && $hour < $end) {
                return $name;
            }
        }

        return null;
    }

    private function reason(int $times, bool $mealMatch, ?string $period, float $pop, bool $likesCategory, string $category): string
    {
        if ($times >= 2) {
            return "You have ordered this {$times} times";
        }

        if ($times === 1) {
            return 'You ordered this before';
        }

        if ($mealMatch) {
            return "A great choice for {$period}";
        }

        if ($pop >= 0.7) {
            return 'Popular with our customers';
        }

        if ($likesCategory) {
            return "Since you like {$category}";
        }

        return 'A favourite from our kitchen';
    }

    /** Best scores first, but at most two per category while there is variety to offer. */
    private function pickDiverse(Collection $scored, int $limit): Collection
    {
        $picked      = collect();
        $perCategory = [];

        foreach ($scored as $row) {
            $categoryId = $row['item']->menu_category_id;

            if (($perCategory[$categoryId] ?? 0) >= 2 && $limit >= 3) {
                continue;
            }

            $picked->push($row);
            $perCategory[$categoryId] = ($perCategory[$categoryId] ?? 0) + 1;

            if ($picked->count() >= $limit) {
                return $picked->values();
            }
        }

        foreach ($scored as $row) {
            if ($picked->count() >= $limit) {
                break;
            }

            if (! $picked->contains(fn ($p) => $p['item']->id === $row['item']->id)) {
                $picked->push($row);
            }
        }

        return $picked->values();
    }
}
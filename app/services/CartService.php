<?php

namespace App\Services;

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\WhatsAppUser;

/**
 * The cart is the customer's draft order. It survives session timeouts,
 * so a customer can leave and come back to the same cart.
 */
class CartService
{
    public const MAX_QUANTITY = 20;

    public function current(WhatsAppUser $user): ?Order
    {
        return Order::where('whats_app_user_id', $user->id)
            ->where('status', Order::STATUS_DRAFT)
            ->latest('id')
            ->first();
    }

    public function add(WhatsAppUser $user, MenuItem $item, int $quantity): Order
    {
        $order = $this->current($user) ?? Order::create([
            'whats_app_user_id' => $user->id,
            'status'            => Order::STATUS_DRAFT,
        ]);

        $line = $order->items()->where('menu_item_id', $item->id)->first();

        if ($line) {
            $line->quantity   = min(self::MAX_QUANTITY, (int) $line->quantity + $quantity);
            $line->name       = $item->name;
            $line->unit_price = $item->price;
            $line->save();
        } else {
            $order->items()->create([
                'menu_item_id' => $item->id,
                'name'         => $item->name,
                'unit_price'   => $item->price,
                'quantity'     => min(self::MAX_QUANTITY, $quantity),
            ]);
        }

        $order->recalculateTotals();

        return $order->fresh();
    }

    public function removeLine(Order $order, int $lineId): void
    {
        $order->items()->whereKey($lineId)->delete();
        $order->recalculateTotals();
    }

    public function clear(WhatsAppUser $user): void
    {
        $order = $this->current($user);

        if ($order) {
            $order->items()->delete();
            $order->delete();
        }
    }

    public function itemCount(?Order $order): int
    {
        return $order ? (int) $order->items()->sum('quantity') : 0;
    }

    /** @return array<int, int> */
    public function itemIds(?Order $order): array
    {
        return $order
            ? $order->items()->whereNotNull('menu_item_id')->pluck('menu_item_id')->map(fn ($id) => (int) $id)->all()
            : [];
    }
}

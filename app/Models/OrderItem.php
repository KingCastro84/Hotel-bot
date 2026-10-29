<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id', 'menu_item_id', 'name', 'unit_price', 'quantity', 'line_total', 'notes',
    ];

    protected static function booted(): void
    {
        // The line total can never disagree with price and quantity.
        static::saving(function (OrderItem $item) {
            $item->line_total = (int) $item->unit_price * (int) $item->quantity;
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }
}

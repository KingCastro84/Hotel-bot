<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    public const STATUS_DRAFT            = 'draft';
    public const STATUS_PLACED           = 'placed';
    public const STATUS_CONFIRMED        = 'confirmed';
    public const STATUS_PREPARING        = 'preparing';
    public const STATUS_READY            = 'ready';
    public const STATUS_OUT_FOR_DELIVERY = 'out_for_delivery';
    public const STATUS_COMPLETED        = 'completed';
    public const STATUS_CANCELLED        = 'cancelled';

    /** Statuses that represent a real order (used for history and popularity). */
    public const COUNTED_STATUSES = [
        self::STATUS_PLACED,
        self::STATUS_CONFIRMED,
        self::STATUS_PREPARING,
        self::STATUS_READY,
        self::STATUS_OUT_FOR_DELIVERY,
        self::STATUS_COMPLETED,
    ];

    public const STATUS_LABELS = [
        self::STATUS_DRAFT            => 'in cart',
        self::STATUS_PLACED           => 'received',
        self::STATUS_CONFIRMED        => 'confirmed',
        self::STATUS_PREPARING        => 'being prepared',
        self::STATUS_READY            => 'ready',
        self::STATUS_OUT_FOR_DELIVERY => 'on the way',
        self::STATUS_COMPLETED        => 'completed',
        self::STATUS_CANCELLED        => 'cancelled',
    ];

    protected $fillable = [
        'whats_app_user_id', 'status', 'fulfillment', 'delivery_address',
        'subtotal', 'delivery_fee', 'total', 'payment_method', 'notes',
        'placed_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'placed_at'    => 'datetime',
            'completed_at' => 'datetime',
            'subtotal'     => 'integer',
            'delivery_fee' => 'integer',
            'total'        => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(WhatsAppUser::class, 'whats_app_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    public function getReferenceAttribute(): string
    {
        return 'ORD-' . str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    public function recalculateTotals(): void
    {
        $subtotal = (int) $this->items()->sum('line_total');
        $fee      = $this->fulfillment === 'delivery' ? (int) config('restaurant.delivery_fee') : 0;

        $this->update([
            'subtotal'     => $subtotal,
            'delivery_fee' => $fee,
            'total'        => $subtotal + $fee,
        ]);
    }

    /** Whole KES the customer has paid against this order. */
    public function amountPaid(): int
    {
        return -((int) $this->ledgerEntries()->where('type', LedgerEntry::TYPE_PAYMENT)->sum('amount'));
    }
}

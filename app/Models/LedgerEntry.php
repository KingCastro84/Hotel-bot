<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line in a customer's account. Entries are append-only: a mistake is fixed
 * with a new adjustment entry, never by editing or deleting an old one.
 */
class LedgerEntry extends Model
{
    public const TYPE_CHARGE     = 'charge';      // amount > 0: order placed
    public const TYPE_PAYMENT    = 'payment';     // amount < 0: customer paid us
    public const TYPE_CREDIT     = 'credit';      // amount < 0: we granted credit or refund due
    public const TYPE_PAYOUT     = 'payout';      // amount > 0: we paid the customer money back
    public const TYPE_ADJUSTMENT = 'adjustment';  // signed: manual correction
    public const TYPE_REVERSAL   = 'reversal';    // amount < 0: an order was cancelled

    protected $fillable = [
        'whats_app_user_id', 'order_id', 'type', 'amount',
        'method', 'reference', 'description', 'created_by',
    ];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Ledger entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Ledger entries cannot be deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(WhatsAppUser::class, 'whats_app_user_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerEntry extends Model
{
    public const TYPE_CHARGE = 'charge';
    public const TYPE_PAYMENT = 'payment';
    public const TYPE_CREDIT = 'credit';
    public const TYPE_PAYOUT = 'payout';
    public const TYPE_ADJUSTMENT = 'adjustment';

    protected $fillable = [
        'whats_app_user_id',
        'order_id',
        'type',
        'amount',
        'method',
        'reference',
        'description',
        'created_by',
    ];
}
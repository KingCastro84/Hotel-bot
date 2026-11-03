<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MpesaPayment extends Model
{
    public const STATUS_PENDING    = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PAID       = 'paid';
    public const STATUS_FAILED     = 'failed';
    public const STATUS_EXPIRED    = 'expired';

    protected $fillable = [
        'order_id', 'whats_app_user_id', 'phone', 'amount',
        'merchant_request_id', 'checkout_request_id', 'status',
        'result_code', 'result_desc', 'receipt', 'paid_at', 'callback_payload',
    ];

    protected function casts(): array
    {
        return [
            'amount'           => 'integer',
            'result_code'      => 'integer',
            'paid_at'          => 'datetime',
            'callback_payload' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(WhatsAppUser::class, 'whats_app_user_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LomiCheckout extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'reference',
        'session_id',
        'type',
        'payable_id',
        'metadata',
        'amount_eur',
        'amount',
        'currency',
        'status',
        'transaction_id',
        'success_redirect',
        'cancel_redirect',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'amount_eur' => 'decimal:2',
            'amount' => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function getRouteKeyName(): string
    {
        return 'reference';
    }
}

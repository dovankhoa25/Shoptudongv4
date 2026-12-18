<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CarotRecharge extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'user_id',
        'account_name',
        'server_id',
        'amount',
        'charge_amount',
        'provider_topup_id',
        'provider_balance_after',
        'carot',
        'transaction_code',
        'status',
        'message',
        'api_response',
        'processed_at',
    ];

    protected $casts = [
        'server_id' => 'integer',
        'amount' => 'integer',
        'charge_amount' => 'integer',
        'provider_balance_after' => 'decimal:2',
        'carot' => 'integer',
        'api_response' => 'array',
        'processed_at' => 'datetime',
    ];

    public function chargedAmount(): int
    {
        return $this->charge_amount === null ? (int) $this->amount : (int) $this->charge_amount;
    }

    public function providerTopupId(): ?string
    {
        return $this->provider_topup_id ?? (ctype_digit((string) $this->transaction_code) ? (string) $this->transaction_code : null);
    }

    public function toolAttempt(): HasOne
    {
        return $this->hasOne(CarotToolAttempt::class, 'order_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

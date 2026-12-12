<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only history of changes to merchants' payment (UPI) accounts.
 */
class PaymentAccountEvent extends Model
{
    public const UPDATED_AT = null;

    public const LABELS = [
        'account_added' => 'UPI account added',
        'account_deleted' => 'UPI account deleted',
        'account_enabled' => 'UPI account enabled',
        'account_disabled' => 'UPI account disabled',
        'default_changed' => 'Default UPI account changed',
        'daily_limit_changed' => 'Daily limit changed',
        'merchant_key_changed' => 'Paytm Merchant Key changed',
    ];

    protected $fillable = [
        'user_id',
        'actor_user_id',
        'payment_account_id',
        'action',
        'meta',
        'ip',
        'user_agent',
    ];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Payment account history is append-only.');
        });
        static::deleting(function () {
            throw new LogicException('Payment account history is append-only.');
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function label(): string
    {
        return self::LABELS[$this->action] ?? $this->action;
    }

    /** Short description of the account this event is about. */
    public function accountSummary(): string
    {
        $meta = $this->meta ?? [];
        $parts = array_filter([
            $meta['label'] ?? null,
            $meta['upi_id'] ?? ($meta['provider_label'] ?? null),
        ]);

        return $parts ? implode(' · ', $parts) : 'Account #'.$this->payment_account_id;
    }
}

<?php

namespace App\Models;

use App\Services\Accounts\AccountBalanceService;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'family_id',
    'name',
    'type',
    'sync_source',
    'external_account_id',
    'sync_token',
    'sync_meta',
    'last_synced_at',
    'sync_failed_at',
    'currency',
    'opening_balance',
    'balance',
    'credit_limit',
    'is_archived',
])]
#[Hidden(['sync_token'])]
class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'opening_balance' => 'decimal:2',
            'balance' => 'decimal:2',
            'credit_limit' => 'decimal:2',
            'is_archived' => 'boolean',
            'sync_token' => 'encrypted',
            'sync_meta' => 'array',
            'last_synced_at' => 'datetime',
            'sync_failed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (Account $account): void {
            if ($account->sync_source === 'monobank') {
                return;
            }

            if ($account->wasRecentlyCreated || $account->wasChanged('opening_balance') || blank($account->balance)) {
                app(AccountBalanceService::class)->recalculateAccount($account);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function transferDestinations(): HasMany
    {
        return $this->hasMany(Transaction::class, 'transfer_destination_account_id');
    }
}

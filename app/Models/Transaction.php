<?php

namespace App\Models;

use App\Services\Accounts\AccountBalanceService;
use Database\Factories\TransactionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'account_id',
    'category_id',
    'created_by',
    'transfer_destination_account_id',
    'type',
    'external_source',
    'external_id',
    'paired_external_id',
    'external_payload',
    'amount',
    'destination_amount',
    'note',
    'exclude_from_analytics',
    'happened_at',
])]
class Transaction extends Model
{
    /** @use HasFactory<TransactionFactory> */
    use HasFactory;

    /**
     * @var array<int, int>
     */
    protected array $affectedAccountIdsForBalanceSync = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'destination_amount' => 'decimal:2',
            'happened_at' => 'datetime',
            'external_payload' => 'array',
            'exclude_from_analytics' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Transaction $transaction): void {
            $transaction->affectedAccountIdsForBalanceSync = $transaction->resolveAffectedAccountIdsForBalanceSync();
        });

        static::saved(function (Transaction $transaction): void {
            app(AccountBalanceService::class)->recalculateAccountsByIds($transaction->affectedAccountIdsForBalanceSync);
        });

        static::deleted(function (Transaction $transaction): void {
            app(AccountBalanceService::class)->recalculateAccountsByIds($transaction->resolveAffectedAccountIdsForBalanceSync());
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function transferDestinationAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'transfer_destination_account_id');
    }

    /**
     * @return array<int, int>
     */
    protected function resolveAffectedAccountIdsForBalanceSync(): array
    {
        return collect([
            $this->account_id,
            $this->transfer_destination_account_id,
            $this->exists ? $this->getRawOriginal('account_id') : null,
            $this->exists ? $this->getRawOriginal('transfer_destination_account_id') : null,
        ])
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}

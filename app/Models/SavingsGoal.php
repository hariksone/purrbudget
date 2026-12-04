<?php

namespace App\Models;

use Database\Factories\SavingsGoalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'family_id',
    'account_id',
    'name',
    'target_amount',
    'current_amount',
    'currency',
    'target_date',
    'external_source',
    'external_id',
    'sync_token',
    'last_synced_at',
    'is_completed',
])]
#[Hidden(['sync_token'])]
class SavingsGoal extends Model
{
    /** @use HasFactory<SavingsGoalFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'target_amount' => 'decimal:2',
            'current_amount' => 'decimal:2',
            'target_date' => 'date',
            'sync_token' => 'encrypted',
            'last_synced_at' => 'datetime',
            'is_completed' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function effectiveCurrentAmount(): float
    {
        if ($this->account_id !== null && $this->account instanceof Account) {
            return round((float) $this->account->balance, 2);
        }

        return round((float) $this->current_amount, 2);
    }

    public function effectiveCurrency(): string
    {
        if ($this->account_id !== null && $this->account instanceof Account) {
            return strtoupper((string) $this->account->currency) ?: 'UAH';
        }

        return strtoupper((string) $this->currency) ?: 'UAH';
    }

    public function progressPercentage(): float
    {
        $target = (float) $this->target_amount;

        if ($target <= 0) {
            return 0.0;
        }

        return round(($this->effectiveCurrentAmount() / $target) * 100, 1);
    }

    public function remainingAmount(): float
    {
        return max(0.0, round((float) $this->target_amount - $this->effectiveCurrentAmount(), 2));
    }
}

<?php

namespace App\Models;

use Carbon\Carbon;
use Database\Factories\RecurringTransactionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'account_id',
    'transfer_destination_account_id',
    'category_id',
    'name',
    'type',
    'amount',
    'frequency',
    'interval',
    'next_run_at',
    'last_run_at',
    'auto_create',
    'is_active',
    'note',
])]
class RecurringTransaction extends Model
{
    /** @use HasFactory<RecurringTransactionFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'interval' => 'integer',
            'next_run_at' => 'date',
            'last_run_at' => 'datetime',
            'auto_create' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function transferDestinationAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'transfer_destination_account_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function advanceNextRunDate(?Carbon $from = null): Carbon
    {
        $base = ($from ?? $this->next_run_at ?? now())->copy()->startOfDay();
        $step = max(1, (int) $this->interval);

        return match ($this->frequency) {
            'weekly' => $base->addWeeks($step),
            'yearly' => $base->addYearsNoOverflow($step),
            default => $base->addMonthsNoOverflow($step),
        };
    }
}

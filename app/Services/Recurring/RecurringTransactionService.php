<?php

namespace App\Services\Recurring;

use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class RecurringTransactionService
{
    public function recordTransaction(RecurringTransaction $recurring, ?Carbon $happenedAt = null): Transaction
    {
        return DB::transaction(function () use ($recurring, $happenedAt): Transaction {
            $timestamp = $happenedAt ?? now();

            $transaction = Transaction::query()->create([
                'user_id' => $recurring->user_id,
                'account_id' => $recurring->account_id,
                'transfer_destination_account_id' => $recurring->type === 'transfer'
                    ? $recurring->transfer_destination_account_id
                    : null,
                'category_id' => $recurring->type === 'transfer' ? null : $recurring->category_id,
                'created_by' => $recurring->user_id,
                'type' => $recurring->type,
                'amount' => $recurring->amount,
                'note' => filled($recurring->note) ? $recurring->note : $recurring->name,
                'happened_at' => $timestamp,
            ]);

            $recurring->forceFill([
                'last_run_at' => $timestamp,
                'next_run_at' => $recurring->advanceNextRunDate()->toDateString(),
            ])->save();

            return $transaction;
        });
    }

    public function processDueAutomaticTransactions(?Carbon $asOf = null): int
    {
        $reference = ($asOf ?? now())->copy();
        // Broaden the SQL pre-filter by +1 day so every timezone ahead of UTC is included,
        // then check exact due date per user's preferred timezone.
        $maxCutoffDate = $reference->copy()->utc()->addDay()->toDateString();
        $processedCount = 0;

        RecurringTransaction::query()
            ->where('is_active', true)
            ->where('auto_create', true)
            ->whereDate('next_run_at', '<=', $maxCutoffDate)
            ->with('user:id,timezone')
            ->orderBy('next_run_at')
            ->orderBy('id')
            ->lazyById(100)
            ->each(function (RecurringTransaction $recurring) use (&$processedCount, $reference, $asOf): void {
                $timezone = $recurring->user instanceof User
                    ? $recurring->user->preferredTimezone()
                    : User::DEFAULT_TIMEZONE;
                $userCutoffDate = $reference->copy()->timezone($timezone)->toDateString();

                if ($recurring->next_run_at === null || $recurring->next_run_at->toDateString() > $userCutoffDate) {
                    return;
                }

                try {
                    $this->recordTransaction($recurring, $asOf ?? now());
                    $processedCount++;
                } catch (Throwable $exception) {
                    report($exception);
                }
            });

        return $processedCount;
    }

    /**
     * @return Collection<int, RecurringTransaction>
     */
    public function upcomingForUser(User|int $user, int $daysAhead = 30, int $limit = 6): Collection
    {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;
        $userModel = $user instanceof User ? $user : User::query()->find($userId);
        $timezone = $userModel?->preferredTimezone() ?? User::DEFAULT_TIMEZONE;
        $untilDate = now($timezone)->addDays($daysAhead)->toDateString();

        return RecurringTransaction::query()
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->whereDate('next_run_at', '<=', $untilDate)
            ->with(['account', 'category', 'transferDestinationAccount'])
            ->orderBy('next_run_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }
}

<?php

namespace App\Services\Accounts;

use App\Models\Account;
use App\Models\Transaction;

class AccountBalanceService
{
    public function recalculateAccountsByIds(array $accountIds): void
    {
        $ids = collect($accountIds)
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        Account::query()
            ->whereIn('id', $ids)
            ->get()
            ->each(fn (Account $account) => $this->recalculateAccount($account));
    }

    public function recalculateAccount(Account $account): void
    {
        if ($account->sync_source === 'monobank') {
            return;
        }

        $income = (float) $account->transactions()
            ->where('type', 'income')
            ->sum('amount');

        $expenses = (float) $account->transactions()
            ->where('type', 'expense')
            ->sum('amount');

        $transferOut = (float) $account->transactions()
            ->where('type', 'transfer')
            ->sum('amount');

        $transferIn = (float) (Transaction::query()
            ->where('transfer_destination_account_id', $account->getKey())
            ->where('type', 'transfer')
            ->selectRaw('COALESCE(SUM(COALESCE(destination_amount, amount)), 0) as total')
            ->value('total') ?? 0);

        $balance = (float) $account->opening_balance + $income - $expenses - $transferOut + $transferIn;

        $account->forceFill([
            'balance' => round($balance, 2),
        ])->saveQuietly();
    }
}

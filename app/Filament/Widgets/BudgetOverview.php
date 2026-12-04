<?php

namespace App\Filament\Widgets;

use App\Models\Account;
use App\Models\Transaction;
use App\Support\MoneyFormatter;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;

class BudgetOverview extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 2;

    protected function getStats(): array
    {
        $userId = auth()->id();
        $accountFilter = $this->filters['account_id'] ?? null;

        $balancesByCurrency = Account::query()
            ->where('user_id', $userId)
            ->when(
                filled($accountFilter),
                fn (Builder $query): Builder => $query->whereKey($accountFilter),
            )
            ->selectRaw('currency, SUM(balance) as total_balance')
            ->groupBy('currency')
            ->pluck('total_balance', 'currency')
            ->all();

        $fallbackCurrency = count($balancesByCurrency) === 1
            ? (string) array_key_first($balancesByCurrency)
            : 'UAH';

        $transactions = $this->getFilteredTransactionsQuery();

        $incomeByCurrency = (clone $transactions)
            ->where('transactions.type', 'income')
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->selectRaw("COALESCE(accounts.currency, 'UAH') as currency, SUM(transactions.amount) as total_amount")
            ->groupBy('accounts.currency')
            ->pluck('total_amount', 'currency')
            ->all();

        $expensesByCurrency = (clone $transactions)
            ->where('transactions.type', 'expense')
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->selectRaw("COALESCE(accounts.currency, 'UAH') as currency, SUM(transactions.amount) as total_amount")
            ->groupBy('accounts.currency')
            ->pluck('total_amount', 'currency')
            ->all();

        $currentBalance = MoneyFormatter::formatCurrencyTotals($balancesByCurrency, $fallbackCurrency);
        $income = MoneyFormatter::formatCurrencyTotals($incomeByCurrency, $fallbackCurrency);
        $expenses = MoneyFormatter::formatCurrencyTotals($expensesByCurrency, $fallbackCurrency);

        return [
            Stat::make(__('budget.dashboard.current_balance'), $currentBalance['primary'])
                ->description($currentBalance['secondary'])
                ->color('warning'),
            Stat::make(__('budget.dashboard.month_income'), $income['primary'])
                ->description($income['secondary'])
                ->color('success'),
            Stat::make(__('budget.dashboard.month_expenses'), $expenses['primary'])
                ->description($expenses['secondary'])
                ->color('danger'),
        ];
    }

    private function getFilteredTransactionsQuery(): Builder
    {
        $userId = auth()->id();
        $filters = $this->filters ?? [];

        return Transaction::query()
            ->where('transactions.user_id', $userId)
            ->when(
                filled($filters['date_from'] ?? null),
                fn (Builder $query): Builder => $query->whereDate('transactions.happened_at', '>=', $filters['date_from']),
                fn (Builder $query): Builder => $query->where('transactions.happened_at', '>=', now()->startOfMonth()),
            )
            ->when(
                filled($filters['date_to'] ?? null),
                fn (Builder $query): Builder => $query->whereDate('transactions.happened_at', '<=', $filters['date_to']),
            )
            ->when(
                filled($filters['account_id'] ?? null),
                fn (Builder $query): Builder => $query->whereHas(
                    'account',
                    fn (Builder $accountQuery): Builder => $accountQuery
                        ->whereKey($filters['account_id'])
                        ->where('user_id', $userId),
                ),
            )
            ->when(
                filled($filters['category_id'] ?? null),
                fn (Builder $query): Builder => $query->whereHas(
                    'category',
                    fn (Builder $categoryQuery): Builder => $categoryQuery
                        ->whereKey($filters['category_id'])
                        ->where('user_id', $userId),
                ),
            );
    }
}

<?php

namespace App\Filament\Widgets;

use App\Models\Account;
use App\Models\Transaction;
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
        $transactions = $this->getFilteredTransactionsQuery();

        $currentBalance = Account::query()
            ->where('user_id', $userId)
            ->when(
                filled($this->filters['account_id'] ?? null),
                fn (Builder $query): Builder => $query->whereKey($this->filters['account_id']),
            )
            ->sum('balance');

        $income = (clone $transactions)
            ->where('type', 'income')
            ->sum('amount');

        $expenses = (clone $transactions)
            ->where('type', 'expense')
            ->sum('amount');

        return [
            Stat::make(__('budget.dashboard.current_balance'), $this->formatMoney($currentBalance))
                ->color('warning'),
            Stat::make(__('budget.dashboard.month_income'), $this->formatMoney($income))
                ->color('success'),
            Stat::make(__('budget.dashboard.month_expenses'), $this->formatMoney($expenses))
                ->color('danger'),
        ];
    }

    private function formatMoney(float|int|string $amount): string
    {
        return __('budget.common.money', [
            'amount' => number_format((float) $amount, 2, '.', ' '),
        ]);
    }

    private function getFilteredTransactionsQuery(): Builder
    {
        $userId = auth()->id();
        $filters = $this->filters ?? [];

        return Transaction::query()
            ->where('user_id', $userId)
            ->when(
                filled($filters['date_from'] ?? null),
                fn (Builder $query): Builder => $query->whereDate('happened_at', '>=', $filters['date_from']),
                fn (Builder $query): Builder => $query->where('happened_at', '>=', now()->startOfMonth()),
            )
            ->when(
                filled($filters['date_to'] ?? null),
                fn (Builder $query): Builder => $query->whereDate('happened_at', '<=', $filters['date_to']),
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

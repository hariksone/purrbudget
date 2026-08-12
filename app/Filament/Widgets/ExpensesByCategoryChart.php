<?php

namespace App\Filament\Widgets;

use App\Models\Transaction;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Database\Eloquent\Builder;

class ExpensesByCategoryChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 3;

    protected ?string $maxHeight = '320px';

    protected int|string|array $columnSpan = 'full';

    protected function getData(): array
    {
        $filters = $this->filters ?? [];
        $userId = auth()->id();

        $categoryExpenses = Transaction::query()
            ->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->where('transactions.user_id', $userId)
            ->where('transactions.type', 'expense')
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
            )
            ->selectRaw('categories.system_key as category_system_key')
            ->selectRaw('COALESCE(categories.name, ?) as category_name', [__('budget.categories.without_category')])
            ->selectRaw('COALESCE(categories.color, ?) as category_color', ['#94A3B8'])
            ->selectRaw('SUM(transactions.amount) as total_amount')
            ->groupBy('categories.system_key', 'categories.name', 'categories.color')
            ->orderByDesc('total_amount')
            ->limit(8)
            ->get();

        return [
            'datasets' => [
                [
                    'label' => __('budget.transaction_types.expense'),
                    'data' => $categoryExpenses->pluck('total_amount')->map(fn ($amount): float => round((float) $amount, 2))->all(),
                    'backgroundColor' => $categoryExpenses->pluck('category_color')->all(),
                ],
            ],
            'labels' => $categoryExpenses
                ->map(fn ($entry): string => filled($entry->category_system_key)
                    ? __("budget.categories.defaults.{$entry->category_system_key}")
                    : $entry->category_name)
                ->all(),
        ];
    }

    public function getHeading(): ?string
    {
        return __('budget.dashboard.expenses_by_category');
    }

    public function getDescription(): ?string
    {
        $filters = $this->filters ?? [];

        if (filled($filters['date_from'] ?? null) || filled($filters['date_to'] ?? null)) {
            return __('budget.dashboard.selected_period');
        }

        return __('budget.dashboard.current_month');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => [
                'legend' => [
                    'position' => 'bottom',
                ],
            ],
        ];
    }

    public function updatedPageFilters(): void
    {
        $this->cachedData = null;
    }
}

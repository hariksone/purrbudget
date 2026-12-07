<?php

namespace App\Filament\Widgets;

use App\Models\User;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use Carbon\Carbon;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Database\Eloquent\Builder;

class ExpensesByCategoryChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 5;

    protected ?string $maxHeight = '300px';

    protected int|string|array $columnSpan = [
        'default' => 'full',
        'lg' => 1,
    ];

    protected function getFilters(): ?array
    {
        $user = auth()->user();
        $userId = auth()->id();

        if (! $userId) {
            return null;
        }

        $baseCurrency = $user instanceof User ? $user->preferredBaseCurrency() : 'UAH';

        $currencies = app(FamilyAccessService::class)
            ->accessibleAccountsQuery($userId)
            ->distinct()
            ->orderBy('currency')
            ->pluck('currency')
            ->map(fn (string $currency): string => strtoupper(trim($currency)) ?: 'UAH')
            ->unique()
            ->values();

        if ($currencies->count() <= 1 && ($currencies->isEmpty() || $currencies->first() === $baseCurrency)) {
            return null;
        }

        $options = [
            'base' => __('budget.dashboard.currency_filter_base', ['currency' => $baseCurrency]),
        ];

        foreach ($currencies as $currency) {
            $options[$currency] = $currency;
        }

        return $options;
    }

    protected function getData(): array
    {
        $filters = $this->filters ?? [];
        $user = auth()->user();
        $userId = auth()->id();
        $baseCurrency = $user instanceof User ? $user->preferredBaseCurrency() : 'UAH';
        $timezone = $user instanceof User ? $user->preferredTimezone() : User::DEFAULT_TIMEZONE;
        $activeCurrencyFilter = filled($this->filter) ? strtoupper($this->filter) : 'BASE';
        $targetCurrency = $activeCurrencyFilter === 'BASE' ? $baseCurrency : $activeCurrencyFilter;

        $exchangeService = app(CurrencyExchangeService::class);
        $familyAccess = app(FamilyAccessService::class);
        $ratesToUah = $exchangeService->ratesToUah();
        $scope = in_array($filters['scope'] ?? null, ['all', 'mine', 'family'], true)
            ? (string) $filters['scope']
            : 'all';

        $rows = $familyAccess
            ->accessibleTransactionsQuery($userId, $scope)
            ->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->where('transactions.type', 'expense')
            ->where('transactions.exclude_from_analytics', false)
            ->when(
                filled($filters['date_from'] ?? null),
                fn (Builder $query): Builder => $query->where(
                    'transactions.happened_at',
                    '>=',
                    Carbon::parse((string) $filters['date_from'], $timezone)->startOfDay()->utc(),
                ),
                fn (Builder $query): Builder => $query->where(
                    'transactions.happened_at',
                    '>=',
                    now($timezone)->startOfMonth()->utc(),
                ),
            )
            ->when(
                filled($filters['date_to'] ?? null),
                fn (Builder $query): Builder => $query->where(
                    'transactions.happened_at',
                    '<=',
                    Carbon::parse((string) $filters['date_to'], $timezone)->endOfDay()->utc(),
                ),
            )
            ->when(
                $activeCurrencyFilter !== 'BASE',
                fn (Builder $query): Builder => $query->where('accounts.currency', $activeCurrencyFilter),
            )
            ->when(
                filled($filters['account_id'] ?? null),
                fn (Builder $query): Builder => $query->whereIn(
                    'transactions.account_id',
                    $familyAccess->accessibleAccountsQuery($userId, $scope)
                        ->whereKey($filters['account_id'])
                        ->select('id'),
                ),
            )
            ->when(
                filled($filters['category_id'] ?? null),
                function (Builder $query) use ($familyAccess, $userId, $filters): Builder {
                    $categoryIds = $familyAccess->matchingCategoryIds($userId, (int) $filters['category_id']);

                    return $categoryIds === []
                        ? $query->whereRaw('1 = 0')
                        : $query->whereIn('transactions.category_id', $categoryIds);
                },
            )
            ->selectRaw('categories.id as category_id')
            ->selectRaw('categories.system_key as category_system_key')
            ->selectRaw('COALESCE(categories.name, ?) as category_name', [__('budget.categories.without_category')])
            ->selectRaw('COALESCE(categories.color, ?) as category_color', ['#94A3B8'])
            ->selectRaw("COALESCE(accounts.currency, 'UAH') as currency")
            ->selectRaw('SUM(transactions.amount) as total_amount')
            ->groupBy('categories.id', 'categories.system_key', 'categories.name', 'categories.color', 'accounts.currency')
            ->get();

        $aggregated = [];

        foreach ($rows as $row) {
            $rowCurrency = strtoupper((string) $row->currency) ?: 'UAH';
            $amount = (float) $row->total_amount;

            if ($activeCurrencyFilter === 'BASE') {
                $converted = $exchangeService->convert($amount, $rowCurrency, $baseCurrency, $ratesToUah);
                $amount = $converted ?? $amount;
            }

            $key = filled($row->category_system_key)
                ? 'system:'.$row->category_system_key
                : ($row->category_id ?? 'uncategorized').':'.$row->category_name;

            if (! isset($aggregated[$key])) {
                $aggregated[$key] = [
                    'label' => filled($row->category_system_key)
                        ? __("budget.categories.defaults.{$row->category_system_key}")
                        : $row->category_name,
                    'color' => $row->category_color,
                    'total' => 0.0,
                ];
            }

            $aggregated[$key]['total'] = round($aggregated[$key]['total'] + $amount, 2);
        }

        $topCategories = collect($aggregated)
            ->sortByDesc('total')
            ->take(8)
            ->values();

        return [
            'datasets' => [
                [
                    'label' => __('budget.transaction_types.expense')." ({$targetCurrency})",
                    'data' => $topCategories->pluck('total')->all(),
                    'backgroundColor' => $topCategories->pluck('color')->all(),
                    'borderRadius' => 8,
                    'borderSkipped' => false,
                    'maxBarThickness' => 22,
                ],
            ],
            'labels' => $topCategories->pluck('label')->all(),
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
            'indexAxis' => 'y',
            'plugins' => [
                'legend' => [
                    'display' => false,
                ],
            ],
            'scales' => [
                'x' => [
                    'grid' => [
                        'color' => 'rgba(120, 113, 108, 0.12)',
                    ],
                ],
                'y' => [
                    'grid' => [
                        'display' => false,
                    ],
                ],
            ],
        ];
    }

    public function updatedPageFilters(): void
    {
        $this->cachedData = null;
    }
}

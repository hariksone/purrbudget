<?php

namespace App\Filament\Widgets;

use App\Models\User;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use Carbon\Carbon;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Database\Eloquent\Builder;

class CashflowTrendChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 4;

    protected ?string $maxHeight = '300px';

    protected int|string|array $columnSpan = [
        'default' => 'full',
        'lg' => 1,
    ];

    public ?string $filter = '6';

    protected function getFilters(): ?array
    {
        return [
            '6' => __('budget.dashboard.last_6_months'),
            '12' => __('budget.dashboard.last_12_months'),
        ];
    }

    protected function getData(): array
    {
        $user = auth()->user();
        $userId = auth()->id();
        $baseCurrency = $user instanceof User ? $user->preferredBaseCurrency() : 'UAH';
        $timezone = $user instanceof User ? $user->preferredTimezone() : User::DEFAULT_TIMEZONE;
        $filters = $this->filters ?? [];

        $monthsCount = (int) ($this->filter === '12' ? 12 : 6);
        $anchorMonth = filled($filters['date_to'] ?? null)
            ? Carbon::parse((string) $filters['date_to'], $timezone)->startOfMonth()
            : now($timezone)->startOfMonth();

        $rangeStartLocal = $anchorMonth->copy()->subMonthsNoOverflow($monthsCount - 1)->startOfMonth();
        $rangeEndLocal = $anchorMonth->copy()->endOfMonth();
        $rangeStart = $rangeStartLocal->copy()->utc();
        $rangeEnd = $rangeEndLocal->copy()->utc();

        /** @var array<string, array{label: string, income: float, expense: float}> $buckets */
        $buckets = [];
        $cursor = $rangeStartLocal->copy();

        for ($index = 0; $index < $monthsCount; $index++) {
            $monthKey = $cursor->format('Y-m');
            $buckets[$monthKey] = [
                'label' => $cursor->copy()->locale(app()->getLocale())->translatedFormat('M Y'),
                'income' => 0.0,
                'expense' => 0.0,
            ];
            $cursor->addMonthNoOverflow();
        }

        $exchangeService = app(CurrencyExchangeService::class);
        $familyAccess = app(FamilyAccessService::class);
        $ratesToUah = $exchangeService->ratesToUah();
        $scope = in_array($filters['scope'] ?? null, ['all', 'mine', 'family'], true)
            ? (string) $filters['scope']
            : 'all';

        $rows = $familyAccess
            ->accessibleTransactionsQuery($userId, $scope)
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->whereIn('transactions.type', ['income', 'expense'])
            ->where('transactions.exclude_from_analytics', false)
            ->whereBetween('transactions.happened_at', [$rangeStart, $rangeEnd])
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
            ->get([
                'transactions.type',
                'transactions.amount',
                'transactions.happened_at',
                'accounts.currency as account_currency',
            ]);

        foreach ($rows as $row) {
            $monthKey = Carbon::parse($row->happened_at, 'UTC')->timezone($timezone)->format('Y-m');

            if (! isset($buckets[$monthKey])) {
                continue;
            }

            $currency = strtoupper((string) ($row->account_currency ?? 'UAH')) ?: 'UAH';
            $converted = $exchangeService->convert((float) $row->amount, $currency, $baseCurrency, $ratesToUah);
            $amount = $converted ?? (float) $row->amount;

            if ($row->type === 'income') {
                $buckets[$monthKey]['income'] = round($buckets[$monthKey]['income'] + $amount, 2);
            } else {
                $buckets[$monthKey]['expense'] = round($buckets[$monthKey]['expense'] + $amount, 2);
            }
        }

        $labels = [];
        $incomes = [];
        $expenses = [];
        $netValues = [];

        foreach ($buckets as $bucket) {
            $labels[] = $bucket['label'];
            $incomes[] = $bucket['income'];
            $expenses[] = $bucket['expense'];
            $netValues[] = round($bucket['income'] - $bucket['expense'], 2);
        }

        return [
            'datasets' => [
                [
                    'label' => __('budget.transaction_types.income')." ({$baseCurrency})",
                    'data' => $incomes,
                    'backgroundColor' => 'rgba(77, 124, 63, 0.85)',
                    'borderColor' => '#4d7c3f',
                    'borderRadius' => 6,
                    'maxBarThickness' => 28,
                ],
                [
                    'label' => __('budget.transaction_types.expense')." ({$baseCurrency})",
                    'data' => $expenses,
                    'backgroundColor' => 'rgba(244, 114, 114, 0.85)',
                    'borderColor' => '#e11d48',
                    'borderRadius' => 6,
                    'maxBarThickness' => 28,
                ],
                [
                    'type' => 'line',
                    'label' => __('budget.dashboard.net_cashflow')." ({$baseCurrency})",
                    'data' => $netValues,
                    'borderColor' => '#3b82f6',
                    'backgroundColor' => 'rgba(59, 130, 246, 0.14)',
                    'borderWidth' => 2.5,
                    'pointRadius' => 3.5,
                    'tension' => 0.35,
                    'fill' => false,
                ],
            ],
            'labels' => $labels,
        ];
    }

    public function getHeading(): ?string
    {
        return __('budget.dashboard.cashflow_heading');
    }

    public function getDescription(): ?string
    {
        return __('budget.dashboard.cashflow_description');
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
            'scales' => [
                'x' => [
                    'grid' => [
                        'display' => false,
                    ],
                ],
                'y' => [
                    'grid' => [
                        'color' => 'rgba(120, 113, 108, 0.12)',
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

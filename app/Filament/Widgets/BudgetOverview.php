<?php

namespace App\Filament\Widgets;

use App\Models\RecurringTransaction;
use App\Models\User;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use App\Support\MoneyFormatter;
use Carbon\Carbon;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;

class BudgetOverview extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 2;

    protected function getColumns(): int|array
    {
        return [
            'default' => 2,
            'lg' => 4,
        ];
    }

    protected function getStats(): array
    {
        $user = auth()->user();
        $userId = auth()->id();
        $baseCurrency = $user instanceof User ? $user->preferredBaseCurrency() : 'UAH';
        $accountFilter = $this->filters['account_id'] ?? null;
        $scope = $this->resolveScope();

        $exchangeService = app(CurrencyExchangeService::class);
        $ratesToUah = $exchangeService->ratesToUah();

        $balancesByCurrency = app(FamilyAccessService::class)
            ->accessibleAccountsQuery($userId, $scope)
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
            : $baseCurrency;

        [$currentStart, $currentEnd, $previousStart, $previousEnd] = $this->resolveComparisonPeriods();

        $incomeByCurrency = $this->totalsByCurrencyForRange($currentStart, $currentEnd, 'income');
        $expensesByCurrency = $this->totalsByCurrencyForRange($currentStart, $currentEnd, 'expense');
        $previousIncomeByCurrency = $this->totalsByCurrencyForRange($previousStart, $previousEnd, 'income');
        $previousExpensesByCurrency = $this->totalsByCurrencyForRange($previousStart, $previousEnd, 'expense');

        $balanceDisplay = $this->formatBalanceStat($balancesByCurrency, $baseCurrency, $fallbackCurrency, $exchangeService, $ratesToUah);
        $incomeDisplay = MoneyFormatter::formatCurrencyTotals($incomeByCurrency, $fallbackCurrency);
        $expensesDisplay = MoneyFormatter::formatCurrencyTotals($expensesByCurrency, $fallbackCurrency);

        $incomeTrend = $this->resolvePeriodComparison(
            $incomeByCurrency,
            $previousIncomeByCurrency,
            $baseCurrency,
            $exchangeService,
            $ratesToUah,
            positiveIsGood: true,
        );
        $expensesTrend = $this->resolvePeriodComparison(
            $expensesByCurrency,
            $previousExpensesByCurrency,
            $baseCurrency,
            $exchangeService,
            $ratesToUah,
            positiveIsGood: false,
        );

        $incomeStat = Stat::make(__('budget.dashboard.month_income'), $incomeDisplay['primary'])
            ->icon('heroicon-o-arrow-trending-up')
            ->color('success')
            ->extraAttributes(['class' => 'mur-stat-income'])
            ->description($this->combineDescriptions($incomeDisplay['secondary'], $incomeTrend['label']));

        if ($incomeTrend['icon'] !== null) {
            $incomeStat->descriptionIcon($incomeTrend['icon'])->descriptionColor($incomeTrend['color']);
        }

        $expensesStat = Stat::make(__('budget.dashboard.month_expenses'), $expensesDisplay['primary'])
            ->icon('heroicon-o-arrow-trending-down')
            ->color('danger')
            ->extraAttributes(['class' => 'mur-stat-expense'])
            ->description($this->combineDescriptions($expensesDisplay['secondary'], $expensesTrend['label']));

        if ($expensesTrend['icon'] !== null) {
            $expensesStat->descriptionIcon($expensesTrend['icon'])->descriptionColor($expensesTrend['color']);
        }

        $safeToSpendStat = $this->buildSafeToSpendStat(
            $user,
            $baseCurrency,
            $scope,
            $accountFilter,
            $exchangeService,
            $ratesToUah,
        );

        return [
            Stat::make(__('budget.dashboard.current_balance'), $balanceDisplay['primary'])
                ->icon('heroicon-o-wallet')
                ->description($balanceDisplay['secondary'])
                ->color('primary')
                ->extraAttributes(['class' => 'mur-stat-hero']),
            $safeToSpendStat,
            $incomeStat,
            $expensesStat,
        ];
    }

    /**
     * @param  array<string, float>  $ratesToUah
     */
    private function buildSafeToSpendStat(
        ?User $user,
        string $baseCurrency,
        string $scope,
        mixed $accountFilter,
        CurrencyExchangeService $exchangeService,
        array $ratesToUah,
    ): Stat {
        $userId = $user?->getKey();
        $timezone = $user instanceof User ? $user->preferredTimezone() : User::DEFAULT_TIMEZONE;
        $localToday = now($timezone)->startOfDay();
        $monthEndLocal = $localToday->copy()->endOfMonth()->startOfDay();
        $daysLeft = max(1, (int) $localToday->diffInDays($monthEndLocal) + 1);

        if ($userId === null) {
            return Stat::make(__('budget.dashboard.safe_to_spend'), MoneyFormatter::format(0, $baseCurrency))
                ->icon('heroicon-o-sparkles')
                ->color('gray');
        }

        $upcomingRecurring = RecurringTransaction::query()
            ->where('user_id', $userId)
            ->where('type', 'expense')
            ->where('is_active', true)
            ->whereBetween('next_run_at', [$localToday->toDateString(), $monthEndLocal->toDateString()])
            ->when(
                filled($accountFilter),
                fn (Builder $query): Builder => $query->where('account_id', (int) $accountFilter),
            )
            ->with('account:id,currency')
            ->get();

        $upcomingRecurringBase = 0.0;

        foreach ($upcomingRecurring as $item) {
            $currency = strtoupper((string) ($item->account?->currency ?: 'UAH'));
            $converted = $exchangeService->convert((float) $item->amount, $currency, $baseCurrency, $ratesToUah);
            $upcomingRecurringBase = round($upcomingRecurringBase + ($converted ?? (float) $item->amount), 2);
        }

        $budgets = app(BudgetProgressService::class)->progressForUser(
            (int) $userId,
            $localToday->copy()->startOfMonth()->utc(),
            $monthEndLocal->copy()->endOfDay()->utc(),
            filled($accountFilter) ? (int) $accountFilter : null,
            filled($this->filters['category_id'] ?? null) ? (int) $this->filters['category_id'] : null,
            $scope,
        );

        if ($budgets->isNotEmpty()) {
            $remainingBudgetsBase = 0.0;

            foreach ($budgets as $item) {
                $remaining = max(0.0, (float) $item['remaining']);
                $currency = strtoupper((string) ($item['budget']->currency ?: 'UAH'));
                $converted = $exchangeService->convert($remaining, $currency, $baseCurrency, $ratesToUah);
                $remainingBudgetsBase = round($remainingBudgetsBase + ($converted ?? $remaining), 2);
            }

            $safeTotal = max(0.0, round($remainingBudgetsBase - $upcomingRecurringBase, 2));
            $perDay = round($safeTotal / $daysLeft, 2);

            if ($safeTotal <= 0.0) {
                return Stat::make(__('budget.dashboard.safe_to_spend'), MoneyFormatter::format(0, $baseCurrency))
                    ->icon('heroicon-o-exclamation-triangle')
                    ->color('warning')
                    ->description(__('budget.dashboard.safe_to_spend_budgets_exhausted', ['days' => $daysLeft]));
            }

            $description = $upcomingRecurringBase > 0
                ? __('budget.dashboard.safe_to_spend_from_budgets_with_recurring', [
                    'days' => $daysLeft,
                    'recurring' => MoneyFormatter::format($upcomingRecurringBase, $baseCurrency),
                ])
                : __('budget.dashboard.safe_to_spend_from_budgets', ['days' => $daysLeft]);

            return Stat::make(__('budget.dashboard.safe_to_spend'), MoneyFormatter::format($perDay, $baseCurrency))
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->description($description);
        }

        $spendableByCurrency = app(FamilyAccessService::class)
            ->accessibleAccountsQuery($userId, $scope)
            ->where('accounts.is_archived', false)
            ->where('accounts.type', '!=', 'savings')
            ->when(
                filled($accountFilter),
                fn (Builder $query): Builder => $query->whereKey($accountFilter),
            )
            ->selectRaw('currency, SUM(balance) as total_balance')
            ->groupBy('currency')
            ->pluck('total_balance', 'currency')
            ->all();

        $spendableBase = $exchangeService->convertTotalsToBaseCurrency($spendableByCurrency, $baseCurrency, $ratesToUah)
            ?? (float) ($spendableByCurrency[$baseCurrency] ?? 0.0);

        $safeTotal = max(0.0, round($spendableBase - $upcomingRecurringBase, 2));
        $perDay = round($safeTotal / $daysLeft, 2);

        $description = $upcomingRecurringBase > 0
            ? __('budget.dashboard.safe_to_spend_from_balance_with_recurring', [
                'days' => $daysLeft,
                'recurring' => MoneyFormatter::format($upcomingRecurringBase, $baseCurrency),
            ])
            : __('budget.dashboard.safe_to_spend_from_balance', ['days' => $daysLeft]);

        return Stat::make(__('budget.dashboard.safe_to_spend'), MoneyFormatter::format($perDay, $baseCurrency))
            ->icon('heroicon-o-sparkles')
            ->color('primary')
            ->description($description);
    }

    /**
     * @param  array<string, float|int|string>  $balancesByCurrency
     * @param  array<string, float>  $ratesToUah
     * @return array{primary: string, secondary: ?string}
     */
    private function formatBalanceStat(
        array $balancesByCurrency,
        string $baseCurrency,
        string $fallbackCurrency,
        CurrencyExchangeService $exchangeService,
        array $ratesToUah,
    ): array {
        $nonZeroCurrencies = array_filter(
            $balancesByCurrency,
            static fn (float|int|string $amount): bool => abs((float) $amount) > 0.00001,
        );

        $needsConversion = count($nonZeroCurrencies) > 1
            || (count($nonZeroCurrencies) === 1 && strtoupper((string) array_key_first($nonZeroCurrencies)) !== $baseCurrency);

        if ($needsConversion) {
            $converted = $exchangeService->convertTotalsToBaseCurrency($balancesByCurrency, $baseCurrency, $ratesToUah);

            if ($converted !== null) {
                $nativeParts = [];

                foreach ($nonZeroCurrencies as $currency => $amount) {
                    $nativeParts[] = MoneyFormatter::format($amount, (string) $currency);
                }

                return [
                    'primary' => MoneyFormatter::format($converted, $baseCurrency),
                    'secondary' => implode(' · ', $nativeParts),
                ];
            }
        }

        return MoneyFormatter::formatCurrencyTotals($balancesByCurrency, $fallbackCurrency);
    }

    /**
     * @return array<string, float|int|string>
     */
    private function totalsByCurrencyForRange(Carbon $from, Carbon $to, string $type): array
    {
        return $this->getFilteredTransactionsQuery($from, $to)
            ->where('transactions.type', $type)
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->selectRaw("COALESCE(accounts.currency, 'UAH') as currency, SUM(transactions.amount) as total_amount")
            ->groupBy('accounts.currency')
            ->pluck('total_amount', 'currency')
            ->all();
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: Carbon, 3: Carbon}
     */
    private function resolveComparisonPeriods(): array
    {
        $user = auth()->user();
        $timezone = $user instanceof User ? $user->preferredTimezone() : User::DEFAULT_TIMEZONE;
        $localNow = now($timezone);
        $filters = $this->filters ?? [];
        $hasCustomRange = filled($filters['date_from'] ?? null) || filled($filters['date_to'] ?? null);

        if (! $hasCustomRange) {
            $currentStartLocal = $localNow->copy()->startOfMonth();
            $currentEndLocal = $localNow->copy()->endOfMonth();
            $previousStartLocal = $currentStartLocal->copy()->subMonthNoOverflow()->startOfMonth();
            $previousEndLocal = $previousStartLocal->copy()->endOfMonth();

            return [
                $currentStartLocal->utc(),
                $currentEndLocal->utc(),
                $previousStartLocal->utc(),
                $previousEndLocal->utc(),
            ];
        }

        $currentStartLocal = filled($filters['date_from'] ?? null)
            ? Carbon::parse((string) $filters['date_from'], $timezone)->startOfDay()
            : $localNow->copy()->startOfMonth();

        $currentEndLocal = filled($filters['date_to'] ?? null)
            ? Carbon::parse((string) $filters['date_to'], $timezone)->endOfDay()
            : $localNow->copy()->endOfDay();

        $days = max(1, (int) $currentStartLocal->copy()->startOfDay()->diffInDays($currentEndLocal->copy()->startOfDay()) + 1);
        $previousEndLocal = $currentStartLocal->copy()->subDay()->endOfDay();
        $previousStartLocal = $previousEndLocal->copy()->subDays($days - 1)->startOfDay();

        return [
            $currentStartLocal->utc(),
            $currentEndLocal->utc(),
            $previousStartLocal->utc(),
            $previousEndLocal->utc(),
        ];
    }

    /**
     * @param  array<string, float|int|string>  $currentByCurrency
     * @param  array<string, float|int|string>  $previousByCurrency
     * @param  array<string, float>  $ratesToUah
     * @return array{label: ?string, icon: ?string, color: ?string}
     */
    private function resolvePeriodComparison(
        array $currentByCurrency,
        array $previousByCurrency,
        string $baseCurrency,
        CurrencyExchangeService $exchangeService,
        array $ratesToUah,
        bool $positiveIsGood,
    ): array {
        $currentTotal = $exchangeService->convertTotalsToBaseCurrency($currentByCurrency, $baseCurrency, $ratesToUah);
        $previousTotal = $exchangeService->convertTotalsToBaseCurrency($previousByCurrency, $baseCurrency, $ratesToUah);

        if ($currentTotal === null || $previousTotal === null || $previousTotal <= 0) {
            return ['label' => null, 'icon' => null, 'color' => null];
        }

        $deltaPercent = round((($currentTotal - $previousTotal) / $previousTotal) * 100, 1);

        if (abs($deltaPercent) < 0.1) {
            return [
                'label' => __('budget.dashboard.period_unchanged'),
                'icon' => null,
                'color' => 'gray',
            ];
        }

        $isIncrease = $deltaPercent > 0;
        $signedPercent = ($isIncrease ? '+' : '').number_format($deltaPercent, 0).'%';

        return [
            'label' => __('budget.dashboard.vs_previous_period', ['percent' => $signedPercent]),
            'icon' => $isIncrease ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down',
            'color' => $isIncrease
                ? ($positiveIsGood ? 'success' : 'danger')
                : ($positiveIsGood ? 'warning' : 'success'),
        ];
    }

    private function combineDescriptions(?string $first, ?string $second): ?string
    {
        $parts = array_filter([$first, $second], static fn (?string $part): bool => filled($part));

        return $parts !== [] ? implode(' · ', $parts) : null;
    }

    private function getFilteredTransactionsQuery(Carbon $from, Carbon $to): Builder
    {
        $userId = auth()->id();
        $filters = $this->filters ?? [];
        $familyAccess = app(FamilyAccessService::class);
        $scope = $this->resolveScope();

        return $familyAccess
            ->accessibleTransactionsQuery($userId, $scope)
            ->where('transactions.exclude_from_analytics', false)
            ->whereBetween('transactions.happened_at', [$from, $to])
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
            );
    }

    private function resolveScope(): string
    {
        $scope = $this->filters['scope'] ?? 'all';

        return in_array($scope, ['all', 'mine', 'family'], true) ? $scope : 'all';
    }
}

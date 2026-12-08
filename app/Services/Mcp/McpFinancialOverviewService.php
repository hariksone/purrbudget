<?php

namespace App\Services\Mcp;

use App\Models\RecurringTransaction;
use App\Models\User;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Lang;

class McpFinancialOverviewService
{
    public function __construct(
        private readonly FamilyAccessService $familyAccessService,
        private readonly CurrencyExchangeService $currencyExchangeService,
        private readonly BudgetProgressService $budgetProgressService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(
        User $user,
        string $period = 'this_month',
        ?string $dateFrom = null,
        ?string $dateTo = null,
        string $scope = 'all',
    ): array {
        $timezone = $user->preferredTimezone();
        $baseCurrency = $user->preferredBaseCurrency();
        $ratesToUah = $this->currencyExchangeService->ratesToUah();

        [$startLocal, $endLocal, $resolvedPeriod] = $this->resolvePeriodBounds($timezone, $period, $dateFrom, $dateTo);
        $startUtc = $startLocal->copy()->utc();
        $endUtc = $endLocal->copy()->utc();

        $balancesByCurrency = $this->familyAccessService
            ->accessibleAccountsQuery($user, $scope)
            ->where('accounts.is_archived', false)
            ->selectRaw('currency, SUM(balance) as total_balance')
            ->groupBy('currency')
            ->pluck('total_balance', 'currency')
            ->mapWithKeys(static fn (mixed $value, mixed $currency): array => [
                strtoupper((string) $currency) ?: 'UAH' => round((float) $value, 2),
            ])
            ->all();

        $netWorthBase = $this->currencyExchangeService->convertTotalsToBaseCurrency(
            $balancesByCurrency,
            $baseCurrency,
            $ratesToUah,
        );

        $incomeByCurrency = $this->totalsByCurrencyForRange($user, $scope, $startUtc, $endUtc, 'income');
        $expensesByCurrency = $this->totalsByCurrencyForRange($user, $scope, $startUtc, $endUtc, 'expense');

        $incomeBase = $this->currencyExchangeService->convertTotalsToBaseCurrency($incomeByCurrency, $baseCurrency, $ratesToUah);
        $expensesBase = $this->currencyExchangeService->convertTotalsToBaseCurrency($expensesByCurrency, $baseCurrency, $ratesToUah);
        $netCashflowBase = ($incomeBase !== null && $expensesBase !== null)
            ? round($incomeBase - $expensesBase, 2)
            : null;

        $topExpenseCategories = $this->topExpenseCategories($user, $scope, $startUtc, $endUtc, $baseCurrency, $ratesToUah);
        $safeToSpend = $this->buildSafeToSpend($user, $scope, $timezone, $baseCurrency, $ratesToUah);

        return [
            'period' => [
                'preset' => $resolvedPeriod,
                'date_from' => $startLocal->toDateString(),
                'date_to' => $endLocal->toDateString(),
                'timezone' => $timezone,
            ],
            'scope' => $scope,
            'base_currency' => $baseCurrency,
            'net_worth' => [
                'base_amount' => $netWorthBase,
                'by_currency' => $balancesByCurrency,
            ],
            'cashflow' => [
                'income_base' => $incomeBase,
                'expense_base' => $expensesBase,
                'net_base' => $netCashflowBase,
                'income_by_currency' => $incomeByCurrency,
                'expense_by_currency' => $expensesByCurrency,
            ],
            'safe_to_spend' => $safeToSpend,
            'top_expense_categories' => $topExpenseCategories,
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    private function resolvePeriodBounds(
        string $timezone,
        string $period,
        ?string $dateFrom,
        ?string $dateTo,
    ): array {
        $now = now($timezone);

        if (filled($dateFrom) || filled($dateTo)) {
            $start = filled($dateFrom)
                ? Carbon::parse((string) $dateFrom, $timezone)->startOfDay()
                : $now->copy()->startOfMonth()->startOfDay();
            $end = filled($dateTo)
                ? Carbon::parse((string) $dateTo, $timezone)->endOfDay()
                : $now->copy()->endOfDay();

            if ($end->lt($start)) {
                [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
            }

            return [$start, $end, 'custom'];
        }

        return match ($period) {
            'last_month' => [
                $now->copy()->subMonthNoOverflow()->startOfMonth()->startOfDay(),
                $now->copy()->subMonthNoOverflow()->endOfMonth()->endOfDay(),
                'last_month',
            ],
            'last_7_days' => [
                $now->copy()->subDays(6)->startOfDay(),
                $now->copy()->endOfDay(),
                'last_7_days',
            ],
            'last_30_days' => [
                $now->copy()->subDays(29)->startOfDay(),
                $now->copy()->endOfDay(),
                'last_30_days',
            ],
            'this_year' => [
                $now->copy()->startOfYear()->startOfDay(),
                $now->copy()->endOfDay(),
                'this_year',
            ],
            default => [
                $now->copy()->startOfMonth()->startOfDay(),
                $now->copy()->endOfMonth()->endOfDay(),
                'this_month',
            ],
        };
    }

    /**
     * @return array<string, float>
     */
    private function totalsByCurrencyForRange(
        User $user,
        string $scope,
        Carbon $startUtc,
        Carbon $endUtc,
        string $type,
    ): array {
        return $this->familyAccessService
            ->accessibleTransactionsQuery($user, $scope)
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->where('transactions.type', $type)
            ->where('transactions.exclude_from_analytics', false)
            ->whereBetween('transactions.happened_at', [$startUtc, $endUtc])
            ->selectRaw("COALESCE(accounts.currency, 'UAH') as currency, SUM(transactions.amount) as total_amount")
            ->groupBy('accounts.currency')
            ->pluck('total_amount', 'currency')
            ->mapWithKeys(static fn (mixed $value, mixed $currency): array => [
                strtoupper((string) $currency) ?: 'UAH' => round((float) $value, 2),
            ])
            ->all();
    }

    /**
     * @param  array<string, float>  $ratesToUah
     * @return list<array{category_id: ?int, name: string, amount_base: float, share_percent: float}>
     */
    private function topExpenseCategories(
        User $user,
        string $scope,
        Carbon $startUtc,
        Carbon $endUtc,
        string $baseCurrency,
        array $ratesToUah,
    ): array {
        $rows = $this->familyAccessService
            ->accessibleTransactionsQuery($user, $scope)
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->where('transactions.type', 'expense')
            ->where('transactions.exclude_from_analytics', false)
            ->whereBetween('transactions.happened_at', [$startUtc, $endUtc])
            ->selectRaw("transactions.category_id, categories.system_key, categories.name as category_name, COALESCE(accounts.currency, 'UAH') as currency, SUM(transactions.amount) as total_amount")
            ->groupBy('transactions.category_id', 'categories.system_key', 'categories.name', 'accounts.currency')
            ->get();

        $grouped = [];
        $totalBase = 0.0;

        foreach ($rows as $row) {
            $currency = strtoupper((string) $row->currency) ?: 'UAH';
            $converted = $this->currencyExchangeService->convert((float) $row->total_amount, $currency, $baseCurrency, $ratesToUah)
                ?? round((float) $row->total_amount, 2);

            $systemKey = filled($row->system_key) ? (string) $row->system_key : null;
            $label = $systemKey !== null && Lang::has("budget.categories.defaults.{$systemKey}")
                ? __("budget.categories.defaults.{$systemKey}")
                : (filled($row->category_name) ? (string) $row->category_name : __('budget.transactions.uncategorized'));

            $bucketKey = $systemKey ?? ($row->category_id !== null ? 'id:'.$row->category_id : 'uncategorized');

            if (! isset($grouped[$bucketKey])) {
                $grouped[$bucketKey] = [
                    'category_id' => $row->category_id !== null ? (int) $row->category_id : null,
                    'name' => $label,
                    'amount_base' => 0.0,
                ];
            }

            $grouped[$bucketKey]['amount_base'] = round($grouped[$bucketKey]['amount_base'] + $converted, 2);
            $totalBase = round($totalBase + $converted, 2);
        }

        usort($grouped, static fn (array $a, array $b): int => $b['amount_base'] <=> $a['amount_base']);

        return collect(array_slice($grouped, 0, 8))
            ->map(static fn (array $item): array => [
                'category_id' => $item['category_id'],
                'name' => $item['name'],
                'amount_base' => $item['amount_base'],
                'share_percent' => $totalBase > 0 ? round(($item['amount_base'] / $totalBase) * 100, 1) : 0.0,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, float>  $ratesToUah
     * @return array<string, mixed>
     */
    private function buildSafeToSpend(
        User $user,
        string $scope,
        string $timezone,
        string $baseCurrency,
        array $ratesToUah,
    ): array {
        $localToday = now($timezone)->startOfDay();
        $monthEndLocal = $localToday->copy()->endOfMonth()->startOfDay();
        $daysLeft = max(1, (int) $localToday->diffInDays($monthEndLocal) + 1);

        $upcomingRecurring = RecurringTransaction::query()
            ->where('user_id', $user->getKey())
            ->where('type', 'expense')
            ->where('is_active', true)
            ->whereBetween('next_run_at', [$localToday->toDateString(), $monthEndLocal->toDateString()])
            ->with('account:id,currency')
            ->get();

        $upcomingRecurringBase = 0.0;

        foreach ($upcomingRecurring as $item) {
            $currency = strtoupper((string) ($item->account?->currency ?: 'UAH'));
            $converted = $this->currencyExchangeService->convert((float) $item->amount, $currency, $baseCurrency, $ratesToUah);
            $upcomingRecurringBase = round($upcomingRecurringBase + ($converted ?? (float) $item->amount), 2);
        }

        $budgets = $this->budgetProgressService->progressForUser(
            $user,
            $localToday->copy()->startOfMonth()->utc(),
            $monthEndLocal->copy()->endOfDay()->utc(),
            null,
            null,
            $scope,
        );

        if ($budgets->isNotEmpty()) {
            $remainingBudgetsBase = 0.0;

            foreach ($budgets as $item) {
                $remaining = max(0.0, (float) $item['remaining']);
                $currency = strtoupper((string) ($item['budget']->currency ?: 'UAH'));
                $converted = $this->currencyExchangeService->convert($remaining, $currency, $baseCurrency, $ratesToUah);
                $remainingBudgetsBase = round($remainingBudgetsBase + ($converted ?? $remaining), 2);
            }

            $safeTotal = max(0.0, round($remainingBudgetsBase - $upcomingRecurringBase, 2));

            return [
                'source' => 'budgets',
                'per_day' => round($safeTotal / $daysLeft, 2),
                'total_remaining' => $safeTotal,
                'days_left_in_month' => $daysLeft,
                'upcoming_recurring_base' => $upcomingRecurringBase,
                'currency' => $baseCurrency,
            ];
        }

        $spendableByCurrency = $this->familyAccessService
            ->accessibleAccountsQuery($user, $scope)
            ->where('accounts.is_archived', false)
            ->where('accounts.type', '!=', 'savings')
            ->selectRaw('currency, SUM(balance) as total_balance')
            ->groupBy('currency')
            ->pluck('total_balance', 'currency')
            ->all();

        $spendableBase = $this->currencyExchangeService->convertTotalsToBaseCurrency($spendableByCurrency, $baseCurrency, $ratesToUah)
            ?? (float) ($spendableByCurrency[$baseCurrency] ?? 0.0);

        $safeTotal = max(0.0, round($spendableBase - $upcomingRecurringBase, 2));

        return [
            'source' => 'spendable_balance',
            'per_day' => round($safeTotal / $daysLeft, 2),
            'total_remaining' => $safeTotal,
            'days_left_in_month' => $daysLeft,
            'upcoming_recurring_base' => $upcomingRecurringBase,
            'currency' => $baseCurrency,
        ];
    }
}

<?php

namespace App\Services\Reports;

use App\Models\User;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use App\Support\MoneyFormatter;
use Carbon\Carbon;

class BudgetReportService
{
    public function __construct(
        private readonly BudgetProgressService $budgetProgressService,
        private readonly CurrencyExchangeService $currencyExchangeService,
        private readonly FamilyAccessService $familyAccessService,
    ) {}

    /**
     * @return array{
     *     period_from: string,
     *     period_to: string,
     *     family_name: ?string,
     *     base_currency: string,
     *     income_primary: string,
     *     income_secondary: ?string,
     *     expenses_primary: string,
     *     expenses_secondary: ?string,
     *     net_formatted: ?string,
     *     top_categories: list<array{label: string, amount_formatted: string}>,
     *     budget_alerts: list<array{category: string, percentage: float, spent_formatted: string, limit_formatted: string, status: string}>,
     *     failed_monobank_accounts: list<string>
     * }
     */
    public function buildSummary(User $user, Carbon $from, Carbon $to): array
    {
        $timezone = $user->preferredTimezone();
        $rangeStart = $from->copy()->timezone($timezone)->startOfDay()->utc();
        $rangeEnd = $to->copy()->timezone($timezone)->endOfDay()->utc();
        $baseCurrency = $user->preferredBaseCurrency();
        $ratesToUah = $this->currencyExchangeService->ratesToUah();
        $familyName = $this->familyAccessService->membershipFor($user)?->family?->name;

        $incomeByCurrency = $this->familyAccessService
            ->accessibleTransactionsQuery($user, 'all')
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->where('transactions.type', 'income')
            ->where('transactions.exclude_from_analytics', false)
            ->whereBetween('transactions.happened_at', [$rangeStart, $rangeEnd])
            ->selectRaw("COALESCE(accounts.currency, 'UAH') as currency, SUM(transactions.amount) as total_amount")
            ->groupBy('accounts.currency')
            ->pluck('total_amount', 'currency')
            ->all();

        $expensesByCurrency = $this->familyAccessService
            ->accessibleTransactionsQuery($user, 'all')
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->where('transactions.type', 'expense')
            ->where('transactions.exclude_from_analytics', false)
            ->whereBetween('transactions.happened_at', [$rangeStart, $rangeEnd])
            ->selectRaw("COALESCE(accounts.currency, 'UAH') as currency, SUM(transactions.amount) as total_amount")
            ->groupBy('accounts.currency')
            ->pluck('total_amount', 'currency')
            ->all();

        $incomeFormatted = MoneyFormatter::formatCurrencyTotals($incomeByCurrency, $baseCurrency);
        $expensesFormatted = MoneyFormatter::formatCurrencyTotals($expensesByCurrency, $baseCurrency);

        $convertedIncome = $this->currencyExchangeService->convertTotalsToBaseCurrency($incomeByCurrency, $baseCurrency, $ratesToUah);
        $convertedExpenses = $this->currencyExchangeService->convertTotalsToBaseCurrency($expensesByCurrency, $baseCurrency, $ratesToUah);

        $netFormatted = ($convertedIncome !== null && $convertedExpenses !== null)
            ? MoneyFormatter::format(round($convertedIncome - $convertedExpenses, 2), $baseCurrency)
            : null;

        $categoryRows = $this->familyAccessService
            ->accessibleTransactionsQuery($user, 'all')
            ->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->where('transactions.type', 'expense')
            ->where('transactions.exclude_from_analytics', false)
            ->whereBetween('transactions.happened_at', [$rangeStart, $rangeEnd])
            ->selectRaw('categories.id as category_id')
            ->selectRaw('categories.system_key as category_system_key')
            ->selectRaw('COALESCE(categories.name, ?) as category_name', [__('budget.categories.without_category')])
            ->selectRaw("COALESCE(accounts.currency, 'UAH') as currency")
            ->selectRaw('SUM(transactions.amount) as total_amount')
            ->groupBy('categories.id', 'categories.system_key', 'categories.name', 'accounts.currency')
            ->get();

        $categoryTotals = [];

        foreach ($categoryRows as $row) {
            $currency = strtoupper((string) $row->currency) ?: 'UAH';
            $converted = $this->currencyExchangeService->convert((float) $row->total_amount, $currency, $baseCurrency, $ratesToUah);
            $amount = $converted ?? (float) $row->total_amount;
            $key = filled($row->category_system_key)
                ? 'sys:'.$row->category_system_key
                : ($row->category_id ?? 'none').':'.$row->category_name;

            if (! isset($categoryTotals[$key])) {
                $categoryTotals[$key] = [
                    'label' => filled($row->category_system_key)
                        ? __("budget.categories.defaults.{$row->category_system_key}")
                        : (string) $row->category_name,
                    'total' => 0.0,
                ];
            }

            $categoryTotals[$key]['total'] = round($categoryTotals[$key]['total'] + $amount, 2);
        }

        $topCategories = collect($categoryTotals)
            ->sortByDesc('total')
            ->take(5)
            ->map(fn (array $entry): array => [
                'label' => $entry['label'],
                'amount_formatted' => MoneyFormatter::format($entry['total'], $baseCurrency),
            ])
            ->values()
            ->all();

        $budgetMonthAnchor = $to->copy()->timezone($timezone);

        $budgetAlerts = $this->budgetProgressService
            ->progressForUser(
                $user,
                $budgetMonthAnchor->copy()->startOfMonth()->utc(),
                $budgetMonthAnchor->copy()->endOfMonth()->utc(),
            )
            ->filter(fn (array $item): bool => in_array($item['status'], ['warning', 'exceeded'], true))
            ->map(fn (array $item): array => [
                'category' => (string) ($item['budget']->category?->display_name ?? __('budget.categories.without_category')),
                'percentage' => $item['percentage'],
                'spent_formatted' => MoneyFormatter::format($item['spent'], $item['budget']->currency),
                'limit_formatted' => MoneyFormatter::format($item['limit'], $item['budget']->currency),
                'status' => $item['status'],
            ])
            ->values()
            ->all();

        $failedMonobankAccounts = $this->familyAccessService
            ->accessibleAccountsQuery($user, 'all')
            ->where('accounts.sync_source', 'monobank')
            ->whereNotNull('accounts.sync_failed_at')
            ->orderBy('accounts.name')
            ->pluck('accounts.name')
            ->all();

        return [
            'period_from' => $from->copy()->timezone($timezone)->format('d.m.Y'),
            'period_to' => $to->copy()->timezone($timezone)->format('d.m.Y'),
            'family_name' => $familyName,
            'base_currency' => $baseCurrency,
            'income_primary' => $incomeFormatted['primary'],
            'income_secondary' => $incomeFormatted['secondary'],
            'expenses_primary' => $expensesFormatted['primary'],
            'expenses_secondary' => $expensesFormatted['secondary'],
            'net_formatted' => $netFormatted,
            'top_categories' => $topCategories,
            'budget_alerts' => $budgetAlerts,
            'failed_monobank_accounts' => $failedMonobankAccounts,
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function formatTelegramMessage(array $summary): string
    {
        $lines = [
            '<b>'.e(__('budget.reports.title', [
                'from' => $summary['period_from'],
                'to' => $summary['period_to'],
            ])).'</b>',
        ];

        if (filled($summary['family_name'] ?? null)) {
            $lines[] = '👨‍👩‍👧 '.e((string) $summary['family_name']);
        }

        $lines[] = '';
        $lines[] = '📈 '.e(__('budget.transaction_types.income')).': <b>'.e($summary['income_primary']).'</b>'
            .(filled($summary['income_secondary']) ? ' ('.e($summary['income_secondary']).')' : '');
        $lines[] = '📉 '.e(__('budget.transaction_types.expense')).': <b>'.e($summary['expenses_primary']).'</b>'
            .(filled($summary['expenses_secondary']) ? ' ('.e($summary['expenses_secondary']).')' : '');

        if (filled($summary['net_formatted'])) {
            $lines[] = '💰 '.e(__('budget.dashboard.net_cashflow')).': <b>'.e($summary['net_formatted']).'</b>';
        }

        if ($summary['top_categories'] !== []) {
            $lines[] = '';
            $lines[] = '<b>'.e(__('budget.reports.top_expenses')).':</b>';

            foreach ($summary['top_categories'] as $entry) {
                $lines[] = '• '.e($entry['label']).': '.e($entry['amount_formatted']);
            }
        }

        if ($summary['budget_alerts'] !== []) {
            $lines[] = '';
            $lines[] = '<b>'.e(__('budget.reports.budget_alerts')).':</b>';

            foreach ($summary['budget_alerts'] as $alert) {
                $icon = $alert['status'] === 'exceeded' ? '🔴' : '🟡';
                $lines[] = "{$icon} ".e($alert['category']).': '.e($alert['spent_formatted']).' / '.e($alert['limit_formatted']).' ('.number_format((float) $alert['percentage'], 0).'%)';
            }
        }

        if ($summary['failed_monobank_accounts'] !== []) {
            $lines[] = '';
            $lines[] = '⚠️ <b>'.e(__('budget.reports.monobank_issues')).':</b> '.e(implode(', ', $summary['failed_monobank_accounts']));
        }

        return implode("\n", $lines);
    }
}

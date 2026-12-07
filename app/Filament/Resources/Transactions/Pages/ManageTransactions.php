<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\User;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use App\Services\Transactions\TransactionFilterService;
use App\Support\MoneyFormatter;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentTimezone;
use Filament\View\PanelsRenderHook;
use Livewire\Attributes\On;

class ManageTransactions extends ManageRecords
{
    protected static string $resource = TransactionResource::class;

    /**
     * @var array<string, array{income: float, expense: float, currency: string}>|null
     */
    private ?array $dailySummariesCache = null;

    public function mount(): void
    {
        parent::mount();

        $hasPeriodFilter = filled($this->tableFilters['period']['date_from'] ?? null)
            || filled($this->tableFilters['period']['date_to'] ?? null);

        if (! $hasPeriodFilter) {
            $timezone = FilamentTimezone::get();
            $today = now($timezone);

            if (! is_array($this->tableFilters)) {
                $this->tableFilters = [];
            }

            $this->tableFilters['period'] = [
                'date_from' => $today->copy()->startOfMonth()->toDateString(),
                'date_to' => $today->copy()->endOfMonth()->toDateString(),
            ];
        }
    }

    #[On('open-quick-transaction')]
    public function openQuickTransaction(): void
    {
        $this->mountAction('createTransaction');
    }

    public function applyPeriodPreset(string $preset): void
    {
        $timezone = FilamentTimezone::get();
        $today = now($timezone);

        [$dateFrom, $dateTo] = match ($preset) {
            'today' => [$today->toDateString(), $today->toDateString()],
            'last_7_days' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
            'this_month' => [$today->copy()->startOfMonth()->toDateString(), $today->copy()->endOfMonth()->toDateString()],
            'last_month' => [
                $today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(),
                $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString(),
            ],
            'this_year' => [$today->copy()->startOfYear()->toDateString(), $today->toDateString()],
            default => [null, null],
        };

        if (! is_array($this->tableFilters)) {
            $this->tableFilters = [];
        }

        $this->tableFilters['period'] = [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ];

        $this->dailySummariesCache = null;
        $this->resetPage();
    }

    public function activePeriodPreset(): ?string
    {
        $dateFrom = $this->tableFilters['period']['date_from'] ?? null;
        $dateTo = $this->tableFilters['period']['date_to'] ?? null;

        if (blank($dateFrom) && blank($dateTo)) {
            return 'all';
        }

        $timezone = FilamentTimezone::get();
        $today = now($timezone);

        $presets = [
            'today' => [$today->toDateString(), $today->toDateString()],
            'last_7_days' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
            'this_month' => [$today->copy()->startOfMonth()->toDateString(), $today->copy()->endOfMonth()->toDateString()],
            'last_month' => [
                $today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(),
                $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString(),
            ],
            'this_year' => [$today->copy()->startOfYear()->toDateString(), $today->toDateString()],
        ];

        foreach ($presets as $key => [$expectedFrom, $expectedTo]) {
            if ($dateFrom === $expectedFrom && $dateTo === $expectedTo) {
                return $key;
            }
        }

        return null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getTabsContentComponent(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                View::make('filament.resources.transactions.summary')
                    ->viewData(fn (): array => [
                        'summary' => $this->getSummaryMetrics(),
                        'activePreset' => $this->activePeriodPreset(),
                    ]),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            TransactionResource::makeQuickCreateAction(function (): void {
                $this->dailySummariesCache = null;
                $this->resetTable();
            }),
            Action::make('exportCsv')
                ->label(__('budget.exports.transactions_csv'))
                ->tooltip(__('budget.exports.transactions_csv_excel'))
                ->icon('heroicon-m-arrow-down-tray')
                ->color('gray')
                ->url(fn (): string => route('exports.transactions.csv', $this->getCsvExportQueryParameters()))
                ->openUrlInNewTab(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getCsvExportQueryParameters(): array
    {
        $filters = is_array($this->tableFilters) ? $this->tableFilters : [];

        return array_filter([
            'scope' => $filters['scope']['value'] ?? null,
            'search' => filled($this->tableSearch) ? trim((string) $this->tableSearch) : null,
            'type' => $filters['type']['value'] ?? null,
            'account_id' => $filters['account_id']['value'] ?? null,
            'category_id' => $filters['category_id']['value'] ?? null,
            'uncategorized' => ! empty($filters['uncategorized']['isActive']) ? 1 : null,
            'analytics' => $filters['analytics']['value'] ?? null,
            'date_from' => $filters['period']['date_from'] ?? null,
            'date_to' => $filters['period']['date_to'] ?? null,
        ], static fn (mixed $value): bool => filled($value));
    }

    /**
     * @return array{income: float, expense: float, currency: string}
     */
    public function getDailySummaryForDate(string $dateString): array
    {
        $user = auth()->user();
        $baseCurrency = $user instanceof User ? $user->preferredBaseCurrency() : 'UAH';

        if (! $user instanceof User) {
            return ['income' => 0.0, 'expense' => 0.0, 'currency' => $baseCurrency];
        }

        if ($this->dailySummariesCache === null) {
            $this->dailySummariesCache = $this->computeDailySummaries($user, $baseCurrency);
        }

        return $this->dailySummariesCache[$dateString] ?? [
            'income' => 0.0,
            'expense' => 0.0,
            'currency' => $baseCurrency,
        ];
    }

    /**
     * @return array{
     *     income_primary: string,
     *     income_secondary: ?string,
     *     expense_primary: string,
     *     expense_secondary: ?string,
     *     net_formatted: string,
     *     net_positive: bool,
     *     net_negative: bool,
     *     total_count: int,
     *     transfers_count: int
     * }
     */
    public function getSummaryMetrics(): array
    {
        $user = auth()->user();
        $baseCurrency = $user instanceof User ? $user->preferredBaseCurrency() : 'UAH';

        if (! $user instanceof User) {
            $zero = MoneyFormatter::format(0, $baseCurrency);

            return [
                'income_primary' => $zero,
                'income_secondary' => null,
                'expense_primary' => $zero,
                'expense_secondary' => null,
                'net_formatted' => $zero,
                'net_positive' => false,
                'net_negative' => false,
                'total_count' => 0,
                'transfers_count' => 0,
            ];
        }

        $params = $this->getCsvExportQueryParameters();
        $scope = in_array($params['scope'] ?? null, ['all', 'mine', 'family'], true)
            ? (string) $params['scope']
            : 'all';

        unset($params['scope']);

        $query = app(FamilyAccessService::class)->accessibleTransactionsQuery($user, $scope);
        app(TransactionFilterService::class)->apply($query, $user, $params);

        $rows = $query
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->selectRaw("transactions.type, COALESCE(accounts.currency, 'UAH') as currency, SUM(CASE WHEN transactions.exclude_from_analytics = 0 THEN transactions.amount ELSE 0 END) as total_amount, COUNT(*) as tx_count")
            ->groupBy('transactions.type', 'accounts.currency')
            ->get();

        $incomeByCurrency = [];
        $expenseByCurrency = [];
        $totalCount = 0;
        $transfersCount = 0;

        foreach ($rows as $row) {
            $currency = strtoupper((string) $row->currency) ?: 'UAH';
            $amount = round((float) $row->total_amount, 2);
            $count = (int) $row->tx_count;
            $totalCount += $count;

            if ($row->type === 'income') {
                $incomeByCurrency[$currency] = round(($incomeByCurrency[$currency] ?? 0.0) + $amount, 2);
            } elseif ($row->type === 'expense') {
                $expenseByCurrency[$currency] = round(($expenseByCurrency[$currency] ?? 0.0) + $amount, 2);
            } elseif ($row->type === 'transfer') {
                $transfersCount += $count;
            }
        }

        $incomeFormatted = MoneyFormatter::formatCurrencyTotals($incomeByCurrency, $baseCurrency);
        $expenseFormatted = MoneyFormatter::formatCurrencyTotals($expenseByCurrency, $baseCurrency);

        $exchangeService = app(CurrencyExchangeService::class);
        $ratesToUah = $exchangeService->ratesToUah();
        $convertedIncome = $exchangeService->convertTotalsToBaseCurrency($incomeByCurrency, $baseCurrency, $ratesToUah);
        $convertedExpense = $exchangeService->convertTotalsToBaseCurrency($expenseByCurrency, $baseCurrency, $ratesToUah);

        if ($convertedIncome !== null && $convertedExpense !== null) {
            $netValue = round($convertedIncome - $convertedExpense, 2);
            $netFormatted = ($netValue > 0 ? '+' : '').MoneyFormatter::format($netValue, $baseCurrency);
        } else {
            $netValue = round(($incomeByCurrency[$baseCurrency] ?? 0.0) - ($expenseByCurrency[$baseCurrency] ?? 0.0), 2);
            $netFormatted = ($netValue > 0 ? '+' : '').MoneyFormatter::format($netValue, $baseCurrency);
        }

        return [
            'income_primary' => $incomeFormatted['primary'],
            'income_secondary' => $incomeFormatted['secondary'],
            'expense_primary' => $expenseFormatted['primary'],
            'expense_secondary' => $expenseFormatted['secondary'],
            'net_formatted' => $netFormatted,
            'net_positive' => $netValue > 0,
            'net_negative' => $netValue < 0,
            'total_count' => $totalCount,
            'transfers_count' => $transfersCount,
        ];
    }

    /**
     * @return array<string, array{income: float, expense: float, currency: string}>
     */
    private function computeDailySummaries(User $user, string $baseCurrency): array
    {
        $timezone = $user->preferredTimezone();
        $records = $this->getTableRecords();

        $dates = [];

        foreach ($records as $record) {
            if ($record->happened_at !== null) {
                $dates[] = $record->happened_at->copy()->timezone($timezone)->toDateString();
            }
        }

        if ($dates === []) {
            return [];
        }

        $minDate = min($dates);
        $maxDate = max($dates);

        $params = $this->getCsvExportQueryParameters();
        $scope = in_array($params['scope'] ?? null, ['all', 'mine', 'family'], true)
            ? (string) $params['scope']
            : 'all';

        unset($params['scope']);

        $query = app(FamilyAccessService::class)->accessibleTransactionsQuery($user, $scope);
        app(TransactionFilterService::class)->apply($query, $user, $params);

        $rows = $query
            ->leftJoin('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->whereIn('transactions.type', ['income', 'expense'])
            ->where('transactions.exclude_from_analytics', false)
            ->whereBetween('transactions.happened_at', [
                Carbon::parse($minDate, $timezone)->startOfDay()->utc(),
                Carbon::parse($maxDate, $timezone)->endOfDay()->utc(),
            ])
            ->get([
                'transactions.type',
                'transactions.amount',
                'transactions.happened_at',
                'accounts.currency as account_currency',
            ]);

        $exchangeService = app(CurrencyExchangeService::class);
        $ratesToUah = $exchangeService->ratesToUah();
        $totals = [];

        foreach ($rows as $row) {
            $dayKey = Carbon::parse($row->happened_at)->timezone($timezone)->toDateString();
            $currency = strtoupper((string) ($row->account_currency ?: 'UAH'));
            $converted = $exchangeService->convert((float) $row->amount, $currency, $baseCurrency, $ratesToUah);
            $amount = $converted ?? (float) $row->amount;

            if (! isset($totals[$dayKey])) {
                $totals[$dayKey] = [
                    'income' => 0.0,
                    'expense' => 0.0,
                    'currency' => $baseCurrency,
                ];
            }

            if ($row->type === 'income') {
                $totals[$dayKey]['income'] = round($totals[$dayKey]['income'] + $amount, 2);
            } elseif ($row->type === 'expense') {
                $totals[$dayKey]['expense'] = round($totals[$dayKey]['expense'] + $amount, 2);
            }
        }

        return $totals;
    }
}

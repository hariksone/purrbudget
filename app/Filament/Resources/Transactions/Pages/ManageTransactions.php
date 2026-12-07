<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\User;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use App\Services\Transactions\TransactionFilterService;
use App\Support\MoneyFormatter;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\View\PanelsRenderHook;
use Livewire\Attributes\On;

class ManageTransactions extends ManageRecords
{
    protected static string $resource = TransactionResource::class;

    #[On('open-quick-transaction')]
    public function openQuickTransaction(): void
    {
        $this->mountAction('createTransaction');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getTabsContentComponent(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                View::make('filament.resources.transactions.summary')
                    ->viewData(fn (): array => ['summary' => $this->getSummaryMetrics()]),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            TransactionResource::makeQuickCreateAction(fn (): mixed => $this->resetTable()),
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
            'date_from' => $filters['period']['date_from'] ?? null,
            'date_to' => $filters['period']['date_to'] ?? null,
        ], static fn (mixed $value): bool => filled($value));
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
            ->selectRaw("transactions.type, COALESCE(accounts.currency, 'UAH') as currency, SUM(transactions.amount) as total_amount, COUNT(*) as tx_count")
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
}

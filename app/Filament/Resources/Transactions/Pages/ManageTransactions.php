<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;

class ManageTransactions extends ManageRecords
{
    protected static string $resource = TransactionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createExpense')
                ->label(__('budget.transactions.add_expense'))
                ->icon('heroicon-m-minus-circle')
                ->color('danger')
                ->url(TransactionResource::getUrl('create', ['type' => 'expense'])),
            Action::make('createIncome')
                ->label(__('budget.transactions.add_income'))
                ->icon('heroicon-m-plus-circle')
                ->color('success')
                ->url(TransactionResource::getUrl('create', ['type' => 'income'])),
            Action::make('createTransfer')
                ->label(__('budget.transactions.add_transfer'))
                ->icon('heroicon-m-arrows-right-left')
                ->color('gray')
                ->url(TransactionResource::getUrl('create', ['type' => 'transfer'])),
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
}

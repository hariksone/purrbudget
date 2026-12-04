<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Livewire\Attributes\On;

class ManageTransactions extends ManageRecords
{
    protected static string $resource = TransactionResource::class;

    #[On('open-quick-transaction')]
    public function openQuickTransaction(): void
    {
        $this->mountAction('createTransaction');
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
}

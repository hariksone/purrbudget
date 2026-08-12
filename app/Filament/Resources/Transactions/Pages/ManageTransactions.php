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
            Action::make('exportCsv')
                ->label(__('budget.exports.transactions_csv'))
                ->icon('heroicon-m-arrow-down-tray')
                ->color('gray')
                ->url(route('exports.transactions.csv'))
                ->openUrlInNewTab(),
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
        ];
    }
}

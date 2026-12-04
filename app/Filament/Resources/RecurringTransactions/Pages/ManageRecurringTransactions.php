<?php

namespace App\Filament\Resources\RecurringTransactions\Pages;

use App\Filament\Resources\RecurringTransactions\RecurringTransactionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageRecurringTransactions extends ManageRecords
{
    protected static string $resource = RecurringTransactionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->mutateDataUsing(function (array $data): array {
                    $data['user_id'] = auth()->id();

                    if (($data['type'] ?? 'expense') !== 'transfer') {
                        $data['transfer_destination_account_id'] = null;
                    } else {
                        $data['category_id'] = null;
                    }

                    return $data;
                }),
        ];
    }
}

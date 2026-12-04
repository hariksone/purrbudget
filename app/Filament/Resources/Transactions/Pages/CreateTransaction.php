<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Contracts\Support\Htmlable;

class CreateTransaction extends CreateRecord
{
    protected static string $resource = TransactionResource::class;

    public function getTitle(): string|Htmlable
    {
        return match (request()->string('type')->toString()) {
            'income' => __('budget.transactions.add_income'),
            'transfer' => __('budget.transactions.add_transfer'),
            default => __('budget.transactions.add_expense'),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return TransactionResource::prepareCreateData($data);
    }
}

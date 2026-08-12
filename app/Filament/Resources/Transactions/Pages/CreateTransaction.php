<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Contracts\Support\Htmlable;

class CreateTransaction extends CreateRecord
{
    public function getTitle(): string|Htmlable
    {
        return match (request()->string('type')->toString()) {
            'expense' => __('budget.transactions.add_expense'),
            'transfer' => __('budget.transactions.add_transfer'),
            default => __('budget.transactions.add_income'),
        };
    }

    protected static string $resource = TransactionResource::class;
}

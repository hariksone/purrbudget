<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Account;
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
        $actorId = auth()->id();
        $accountOwnerId = isset($data['account_id'])
            ? Account::query()->whereKey($data['account_id'])->value('user_id')
            : null;

        $data['user_id'] = $accountOwnerId ?? $actorId;
        $data['created_by'] = $actorId;

        if (($data['type'] ?? 'expense') !== 'transfer') {
            $data['transfer_destination_account_id'] = null;
            $data['destination_amount'] = null;
        }

        return $data;
    }
}

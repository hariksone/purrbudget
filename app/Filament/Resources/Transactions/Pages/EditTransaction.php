<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Category;
use App\Models\Transaction;
use App\Services\Family\FamilyAccessService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;

class EditTransaction extends EditRecord
{
    protected static string $resource = TransactionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->visible(fn (): bool => TransactionResource::canDelete($this->getRecord())),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $record = $this->getRecord();

        if (! $record instanceof Transaction) {
            return $data;
        }

        if (filled($data['category_id'] ?? null)) {
            $selectedCategory = Category::query()->find((int) $data['category_id']);

            if ($selectedCategory instanceof Category) {
                $data['category_id'] = (int) app(FamilyAccessService::class)
                    ->resolveEquivalentCategoryForOwner((int) $record->user_id, $selectedCategory)
                    ->getKey();
            }
        }

        if (! TransactionResource::hasLockedMonobankFields($record, 'edit')) {
            $data['user_id'] = $record->user_id;
            $data['created_by'] = $record->created_by;

            if (($data['type'] ?? $record->type) !== 'transfer') {
                $data['transfer_destination_account_id'] = null;
                $data['destination_amount'] = null;
            }

            return $data;
        }

        return array_merge([
            'user_id' => $record->user_id,
            'account_id' => $record->account_id,
            'created_by' => $record->created_by,
            'transfer_destination_account_id' => $record->transfer_destination_account_id,
            'type' => $record->type,
            'external_source' => $record->external_source,
            'external_id' => $record->external_id,
            'external_payload' => $record->external_payload,
            'amount' => $record->amount,
            'destination_amount' => $record->destination_amount,
            'happened_at' => $record->happened_at,
        ], Arr::only($data, [
            'category_id',
            'note',
            'exclude_from_analytics',
        ]));
    }
}

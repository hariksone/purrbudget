<?php

namespace App\Filament\Resources\Budgets\Pages;

use App\Filament\Resources\Budgets\BudgetResource;
use App\Services\Family\FamilyAccessService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageBudgets extends ManageRecords
{
    protected static string $resource = BudgetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->mutateDataUsing(function (array $data): array {
                    $userId = auth()->id();
                    $access = app(FamilyAccessService::class);
                    $familyId = $access->canEditFamilyResources($userId) ? $access->familyIdFor($userId) : null;

                    $data['user_id'] = $userId;
                    $data['family_id'] = (! empty($data['share_with_family']) && $familyId !== null)
                        ? $familyId
                        : null;
                    unset($data['share_with_family']);

                    return $data;
                }),
        ];
    }
}

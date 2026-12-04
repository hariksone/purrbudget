<?php

namespace App\Filament\Resources\CategoryRules\Pages;

use App\Filament\Resources\CategoryRules\CategoryRuleResource;
use App\Services\Categories\CategoryRuleMatcher;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;

class ManageCategoryRules extends ManageRecords
{
    protected static string $resource = CategoryRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('applyAllRules')
                ->label(__('budget.category_rules.apply_all_action'))
                ->icon('heroicon-o-sparkles')
                ->color('gray')
                ->schema([
                    Toggle::make('only_uncategorized')
                        ->label(__('budget.category_rules.only_uncategorized'))
                        ->default(true),
                ])
                ->action(function (array $data, CategoryRuleMatcher $matcher): void {
                    $updatedCount = $matcher->applyRulesToExistingTransactions(
                        (int) auth()->id(),
                        null,
                        (bool) ($data['only_uncategorized'] ?? true),
                    );

                    Notification::make()
                        ->title(__('budget.category_rules.apply_success_title'))
                        ->body(__('budget.category_rules.apply_success_body', [
                            'count' => $updatedCount,
                        ]))
                        ->success()
                        ->send();
                }),
            CreateAction::make()
                ->mutateDataUsing(function (array $data): array {
                    $data['user_id'] = auth()->id();

                    return $data;
                }),
        ];
    }
}

<?php

namespace App\Filament\Resources\SavingsGoals\Pages;

use App\Filament\Resources\SavingsGoals\SavingsGoalResource;
use App\Services\Family\FamilyAccessService;
use App\Services\Monobank\MonobankSyncService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Throwable;

class ManageSavingsGoals extends ManageRecords
{
    protected static string $resource = SavingsGoalResource::class;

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
                    $data['current_amount'] ??= 0;
                    unset($data['share_with_family']);

                    return $data;
                }),
            Action::make('importMonobankJar')
                ->label(__('budget.savings_goals.import_jar_action'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('warning')
                ->steps([
                    Step::make(__('budget.accounts.token_step'))
                        ->schema([
                            TextInput::make('token')
                                ->label(__('budget.accounts.monobank_token'))
                                ->helperText(__('budget.accounts.monobank_token_help'))
                                ->password()
                                ->revealable()
                                ->live(onBlur: true)
                                ->required(),
                        ]),
                    Step::make(__('budget.savings_goals.jar_step'))
                        ->schema([
                            Select::make('jar_id')
                                ->label(__('budget.savings_goals.monobank_jar'))
                                ->options(function (Get $get): array {
                                    try {
                                        return app(MonobankSyncService::class)->getJarOptions((string) $get('token'));
                                    } catch (Throwable) {
                                        return [];
                                    }
                                })
                                ->helperText(__('budget.savings_goals.monobank_jar_help'))
                                ->searchable()
                                ->preload()
                                ->required(),
                        ]),
                ])
                ->modalWidth('4xl')
                ->action(function (array $data, MonobankSyncService $monobankSyncService): void {
                    try {
                        $goal = $monobankSyncService->importJar(
                            $data['token'],
                            $data['jar_id'],
                            auth()->id(),
                        );

                        Notification::make()
                            ->title(__('budget.savings_goals.import_jar_success_title'))
                            ->body(__('budget.savings_goals.import_jar_success_body', [
                                'name' => $goal->name,
                            ]))
                            ->success()
                            ->send();
                    } catch (Throwable $exception) {
                        report($exception);

                        Notification::make()
                            ->title(__('budget.savings_goals.import_jar_error_title'))
                            ->body(__('budget.savings_goals.import_jar_error_body'))
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }
}

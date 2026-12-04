<?php

namespace App\Filament\Resources\Accounts\Pages;

use App\Filament\Resources\Accounts\AccountResource;
use App\Services\Family\FamilyAccessService;
use App\Services\Monobank\MonobankSyncService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Throwable;

class ManageAccounts extends ManageRecords
{
    protected static string $resource = AccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->mutateDataUsing(function (array $data): array {
                    $userId = auth()->id();
                    $familyId = app(FamilyAccessService::class)->familyIdFor($userId);

                    $data['user_id'] = $userId;
                    $data['family_id'] = (! empty($data['share_with_family']) && $familyId !== null)
                        ? $familyId
                        : null;
                    unset($data['share_with_family']);

                    return $data;
                }),
            Action::make('syncMonobank')
                ->label(__('budget.accounts.sync_action'))
                ->icon('heroicon-o-arrow-path')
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
                    Step::make(__('budget.accounts.card_step'))
                        ->schema([
                            Select::make('mono_account_id')
                                ->label(__('budget.accounts.monobank_card'))
                                ->options(function (Get $get): array {
                                    try {
                                        return app(MonobankSyncService::class)->getAccountOptions((string) $get('token'));
                                    } catch (Throwable) {
                                        return [];
                                    }
                                })
                                ->helperText(__('budget.accounts.monobank_card_help'))
                                ->searchable()
                                ->preload()
                                ->required(),
                            Placeholder::make('mono_limit_note')
                                ->label(__('budget.accounts.api_limits'))
                                ->content(__('budget.accounts.api_limits_help')),
                        ]),
                ])
                ->modalWidth('4xl')
                ->action(function (array $data, MonobankSyncService $monobankSyncService): void {
                    try {
                        $result = $monobankSyncService->importAccount(
                            $data['token'],
                            $data['mono_account_id'],
                            auth()->id(),
                        );

                        Notification::make()
                            ->title(__('budget.accounts.import_success_title'))
                            ->body(__('budget.accounts.import_success_body', [
                                'account' => $result['account']->name,
                                'count' => $result['imported_count'],
                            ]))
                            ->success()
                            ->send();
                    } catch (Throwable $exception) {
                        report($exception);

                        Notification::make()
                            ->title(__('budget.accounts.import_error_title'))
                            ->body(__('budget.accounts.import_error_body'))
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }
}

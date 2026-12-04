<?php

namespace App\Filament\Resources\Accounts;

use App\Filament\Resources\Accounts\Pages\ManageAccounts;
use App\Models\Account;
use App\Services\Monobank\MonobankSyncService;
use App\Support\MoneyFormatter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Throwable;
use UnitEnum;

class AccountResource extends Resource
{
    protected static ?string $model = Account::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-wallet';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label(__('budget.common.name'))
                    ->required()
                    ->maxLength(255),
                Select::make('type')
                    ->label(__('budget.common.type'))
                    ->options(static::typeOptions())
                    ->default('cash')
                    ->required(),
                TextInput::make('currency')
                    ->label(__('budget.common.currency'))
                    ->default('UAH')
                    ->required()
                    ->alpha()
                    ->length(3)
                    ->dehydrateStateUsing(fn (?string $state): string => strtoupper(trim((string) $state)) ?: 'UAH'),
                TextInput::make('opening_balance')
                    ->label(__('budget.accounts.opening_balance'))
                    ->numeric()
                    ->default(0)
                    ->disabled(fn (?Account $record): bool => $record?->sync_source === 'monobank')
                    ->required(),
                TextInput::make('balance')
                    ->label(__('budget.common.balance'))
                    ->numeric()
                    ->disabled()
                    ->dehydrated(false)
                    ->visible(fn (?Account $record): bool => $record !== null),
                TextInput::make('credit_limit')
                    ->label(__('budget.accounts.credit_limit'))
                    ->numeric()
                    ->default(0)
                    ->visible(fn (?Account $record): bool => $record?->sync_source === 'monobank')
                    ->disabled(),
                Toggle::make('is_archived')
                    ->label(__('budget.accounts.archived_account')),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('budget.accounts.single'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('type')
                    ->label(__('budget.common.type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => static::typeOptions()[$state] ?? $state),
                TextColumn::make('balance')
                    ->label(__('budget.common.balance'))
                    ->alignEnd()
                    ->description(function (Account $record): ?string {
                        if ($record->sync_source !== 'monobank' || (float) $record->credit_limit <= 0) {
                            return null;
                        }

                        return __('budget.accounts.credit_limit_amount', [
                            'amount' => MoneyFormatter::format($record->credit_limit, $record->currency),
                        ]);
                    })
                    ->formatStateUsing(fn ($state, Account $record): string => MoneyFormatter::format($state, $record->currency)),
                IconColumn::make('is_archived')
                    ->label(__('budget.accounts.archived'))
                    ->boolean(),
            ])
            ->recordActions([
                Action::make('syncMonobank')
                    ->label(__('budget.accounts.sync_action'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->visible(fn (Account $record): bool => $record->sync_source === 'monobank')
                    ->requiresConfirmation()
                    ->modalHeading(__('budget.accounts.sync_modal_heading'))
                    ->modalDescription(__('budget.accounts.sync_modal_description'))
                    ->action(function (Account $record, MonobankSyncService $monobankSyncService): void {
                        try {
                            $importedCount = $monobankSyncService->syncAccount(
                                $record,
                                null,
                                auth()->id(),
                            );

                            Notification::make()
                                ->title(__('budget.accounts.sync_success_title'))
                                ->body(__('budget.accounts.sync_success_body', [
                                    'account' => $record->name,
                                    'count' => $importedCount,
                                ]))
                                ->success()
                                ->send();
                        } catch (Throwable $exception) {
                            report($exception);

                            Notification::make()
                                ->title(__('budget.accounts.sync_error_title'))
                                ->body(__('budget.accounts.sync_error_body'))
                                ->danger()
                                ->send();
                        }
                    }),
                EditAction::make()
                    ->mutateDataUsing(function (array $data): array {
                        unset($data['user_id']);

                        return $data;
                    }),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageAccounts::route('/'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('budget.accounts.plural');
    }

    public static function getModelLabel(): string
    {
        return __('budget.accounts.single');
    }

    public static function getPluralModelLabel(): string
    {
        return __('budget.accounts.plural');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('budget.common.settings');
    }

    public static function getEloquentQuery(): Builder
    {
        $userId = auth()->id();

        return parent::getEloquentQuery()->when(
            $userId,
            fn (Builder $query): Builder => $query->where('user_id', $userId),
            fn (Builder $query): Builder => $query->whereRaw('1 = 0'),
        );
    }

    /**
     * @return array<string, string>
     */
    protected static function typeOptions(): array
    {
        return [
            'cash' => __('budget.account_types.cash'),
            'card' => __('budget.account_types.card'),
            'bank' => __('budget.account_types.bank'),
            'savings' => __('budget.account_types.savings'),
        ];
    }
}

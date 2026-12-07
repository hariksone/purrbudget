<?php

namespace App\Filament\Resources\SavingsGoals;

use App\Filament\Resources\SavingsGoals\Pages\ManageSavingsGoals;
use App\Models\SavingsGoal;
use App\Services\Family\FamilyAccessService;
use App\Services\Monobank\MonobankSyncService;
use App\Support\MoneyFormatter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Throwable;
use UnitEnum;

class SavingsGoalResource extends Resource
{
    protected static ?string $model = SavingsGoal::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-trophy';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label(__('budget.common.name'))
                    ->required()
                    ->maxLength(255),
                Select::make('account_id')
                    ->label(__('budget.savings_goals.linked_account'))
                    ->helperText(__('budget.savings_goals.linked_account_help'))
                    ->relationship(
                        'account',
                        'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query->whereIn(
                            'id',
                            app(FamilyAccessService::class)->accessibleAccountsQuery(auth()->id())->select('id'),
                        ),
                    )
                    ->rule(fn (): Exists => Rule::exists('accounts', 'id')->whereIn(
                        'id',
                        app(FamilyAccessService::class)->accessibleAccountsQuery(auth()->id())->pluck('id')->all(),
                    ))
                    ->disabled(fn (?SavingsGoal $record): bool => $record?->external_source === 'monobank_jar')
                    ->searchable()
                    ->preload()
                    ->live(),
                TextInput::make('target_amount')
                    ->label(__('budget.savings_goals.target_amount'))
                    ->numeric()
                    ->minValue(0.01)
                    ->rule('gt:0')
                    ->required(),
                TextInput::make('current_amount')
                    ->label(__('budget.savings_goals.current_amount'))
                    ->numeric()
                    ->minValue(0)
                    ->default(0)
                    ->disabled(fn (Get $get, ?SavingsGoal $record): bool => filled($get('account_id')) || $record?->external_source === 'monobank_jar')
                    ->required(fn (Get $get): bool => blank($get('account_id'))),
                TextInput::make('currency')
                    ->label(__('budget.common.currency'))
                    ->default('UAH')
                    ->required()
                    ->alpha()
                    ->length(3)
                    ->disabled(fn (Get $get, ?SavingsGoal $record): bool => filled($get('account_id')) || $record?->external_source === 'monobank_jar')
                    ->dehydrateStateUsing(fn (?string $state): string => strtoupper(trim((string) $state)) ?: 'UAH'),
                DatePicker::make('target_date')
                    ->label(__('budget.savings_goals.target_date')),
                Toggle::make('share_with_family')
                    ->label(__('budget.family.share_with_family'))
                    ->helperText(__('budget.family.share_goal_help'))
                    ->formatStateUsing(fn (?SavingsGoal $record): bool => $record?->family_id !== null)
                    ->visible(function (?SavingsGoal $record): bool {
                        $access = app(FamilyAccessService::class);

                        if (! $access->canEditFamilyResources(auth()->id())) {
                            return false;
                        }

                        return $record === null || (int) $record->user_id === (int) auth()->id();
                    }),
                Toggle::make('is_completed')
                    ->label(__('budget.savings_goals.is_completed'))
                    ->default(false),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['account', 'user']))
            ->defaultSort('is_completed', 'asc')
            ->columns([
                TextColumn::make('name')
                    ->label(__('budget.common.name'))
                    ->description(function (SavingsGoal $record): ?string {
                        $parts = [];

                        if ($record->external_source === 'monobank_jar') {
                            $parts[] = __('budget.savings_goals.monobank_jar_badge');
                        } elseif ($record->account) {
                            $parts[] = $record->account->name;
                        }

                        if ($record->family_id !== null) {
                            $parts[] = (int) $record->user_id !== (int) auth()->id()
                                ? __('budget.family.shared_by', ['owner' => $record->user?->name ?? ''])
                                : __('budget.family.shared_badge');
                        }

                        return $parts !== [] ? implode(' · ', $parts) : null;
                    })
                    ->searchable()
                    ->sortable(),
                TextColumn::make('progress')
                    ->label(__('budget.savings_goals.progress'))
                    ->state(fn (SavingsGoal $record): string => number_format($record->progressPercentage(), 0).'%')
                    ->badge()
                    ->color(fn (SavingsGoal $record): string => $record->progressPercentage() >= 100 ? 'success' : 'warning'),
                TextColumn::make('current_amount')
                    ->label(__('budget.savings_goals.current_amount'))
                    ->alignEnd()
                    ->extraCellAttributes(['class' => 'mur-sensitive'])
                    ->state(fn (SavingsGoal $record): string => MoneyFormatter::format(
                        $record->effectiveCurrentAmount(),
                        $record->effectiveCurrency(),
                    )),
                TextColumn::make('target_amount')
                    ->label(__('budget.savings_goals.target_amount'))
                    ->alignEnd()
                    ->extraCellAttributes(['class' => 'mur-sensitive'])
                    ->state(fn (SavingsGoal $record): string => MoneyFormatter::format(
                        $record->target_amount,
                        $record->effectiveCurrency(),
                    )),
                TextColumn::make('target_date')
                    ->label(__('budget.savings_goals.target_date'))
                    ->date('d.m.Y')
                    ->placeholder('—')
                    ->sortable(),
                IconColumn::make('is_completed')
                    ->label(__('budget.savings_goals.is_completed'))
                    ->boolean(),
            ])
            ->recordActions([
                Action::make('contribute')
                    ->label(__('budget.savings_goals.contribute_action'))
                    ->icon('heroicon-o-plus-circle')
                    ->color('success')
                    ->visible(fn (SavingsGoal $record): bool => $record->account_id === null
                        && $record->external_source !== 'monobank_jar'
                        && static::canEdit($record))
                    ->schema([
                        TextInput::make('amount')
                            ->label(__('budget.common.amount'))
                            ->numeric()
                            ->minValue(0.01)
                            ->rule('gt:0')
                            ->required(),
                    ])
                    ->action(function (SavingsGoal $record, array $data): void {
                        if (! static::canEdit($record)) {
                            return;
                        }

                        $newAmount = round((float) $record->current_amount + (float) $data['amount'], 2);

                        $record->forceFill([
                            'current_amount' => $newAmount,
                            'is_completed' => $newAmount >= (float) $record->target_amount,
                        ])->save();

                        Notification::make()
                            ->title(__('budget.savings_goals.contribute_success_title'))
                            ->body(__('budget.savings_goals.contribute_success_body', [
                                'name' => $record->name,
                                'amount' => MoneyFormatter::format($newAmount, $record->effectiveCurrency()),
                            ]))
                            ->success()
                            ->send();
                    }),
                Action::make('syncMonobankJar')
                    ->label(__('budget.savings_goals.sync_jar_action'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->visible(fn (SavingsGoal $record): bool => $record->external_source === 'monobank_jar'
                        && (int) $record->user_id === (int) auth()->id())
                    ->action(function (SavingsGoal $record, MonobankSyncService $monobankSyncService): void {
                        try {
                            $synced = $monobankSyncService->syncJar($record);

                            Notification::make()
                                ->title(__('budget.savings_goals.sync_jar_success_title'))
                                ->body(__('budget.savings_goals.sync_jar_success_body', [
                                    'name' => $synced->name,
                                    'amount' => MoneyFormatter::format($synced->current_amount, $synced->currency),
                                ]))
                                ->success()
                                ->send();
                        } catch (Throwable $exception) {
                            report($exception);

                            Notification::make()
                                ->title(__('budget.savings_goals.sync_jar_error_title'))
                                ->body(__('budget.savings_goals.sync_jar_error_body'))
                                ->danger()
                                ->send();
                        }
                    }),
                EditAction::make()
                    ->visible(fn (SavingsGoal $record): bool => static::canEdit($record))
                    ->mutateDataUsing(function (array $data, SavingsGoal $record): array {
                        unset($data['user_id']);

                        if ((int) $record->user_id === (int) auth()->id() && array_key_exists('share_with_family', $data)) {
                            $familyId = app(FamilyAccessService::class)->familyIdFor(auth()->id());
                            $data['family_id'] = (! empty($data['share_with_family']) && $familyId !== null)
                                ? $familyId
                                : null;
                        }

                        unset($data['share_with_family']);

                        return $data;
                    }),
                DeleteAction::make()
                    ->visible(fn (SavingsGoal $record): bool => static::canDelete($record)),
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
            'index' => ManageSavingsGoals::route('/'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('budget.savings_goals.plural');
    }

    public static function getModelLabel(): string
    {
        return __('budget.savings_goals.single');
    }

    public static function getPluralModelLabel(): string
    {
        return __('budget.savings_goals.plural');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('budget.common.planning');
    }

    public static function getEloquentQuery(): Builder
    {
        return app(FamilyAccessService::class)->accessibleSavingsGoalsQuery(auth()->id());
    }

    public static function canEdit(Model $record): bool
    {
        if (! $record instanceof SavingsGoal) {
            return parent::canEdit($record);
        }

        return parent::canEdit($record)
            && app(FamilyAccessService::class)->canEditSavingsGoal(auth()->id(), $record);
    }

    public static function canDelete(Model $record): bool
    {
        if (! $record instanceof SavingsGoal) {
            return parent::canDelete($record);
        }

        return parent::canDelete($record)
            && app(FamilyAccessService::class)->canEditSavingsGoal(auth()->id(), $record);
    }
}

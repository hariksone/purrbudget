<?php

namespace App\Filament\Resources\Budgets;

use App\Filament\Resources\Budgets\Pages\ManageBudgets;
use App\Models\Budget;
use App\Models\Category;
use App\Services\Family\FamilyAccessService;
use App\Support\MoneyFormatter;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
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
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class BudgetResource extends Resource
{
    protected static ?string $model = Budget::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calculator';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('category_id')
                    ->label(__('budget.categories.single'))
                    ->relationship(
                        'category',
                        'name',
                        modifyQueryUsing: fn (Builder $query, ?Budget $record): Builder => $query
                            ->where('type', 'expense')
                            ->where(function (Builder $catQuery) use ($record): void {
                                $catQuery->where('user_id', auth()->id());

                                if ($record?->category_id !== null) {
                                    $catQuery->orWhereKey($record->category_id);
                                }
                            }),
                    )
                    ->rule(function (?Budget $record): Exists {
                        $rule = Rule::exists('categories', 'id')->where('type', 'expense');

                        if ($record === null || (int) $record->user_id === (int) auth()->id()) {
                            $rule->where('user_id', auth()->id());
                        } else {
                            $rule->whereIn('user_id', [auth()->id(), $record->user_id]);
                        }

                        return $rule;
                    })
                    ->rule(function (Get $get, ?Budget $record): Unique {
                        $ownerId = $record?->user_id ?? auth()->id();
                        $currency = strtoupper(trim((string) $get('currency'))) ?: 'UAH';
                        $month = filled($get('month')) ? trim((string) $get('month')) : null;

                        $rule = Rule::unique('budgets', 'category_id')
                            ->where('user_id', $ownerId)
                            ->where('currency', $currency);

                        if ($month !== null) {
                            $rule->where('month', $month);
                        } else {
                            $rule->whereNull('month');
                        }

                        if ($record !== null) {
                            $rule->ignore($record->getKey());
                        }

                        return $rule;
                    })
                    ->getOptionLabelFromRecordUsing(fn (Category $record): string => $record->display_name)
                    ->searchable()
                    ->preload()
                    ->required(),
                TextInput::make('amount')
                    ->label(__('budget.budgets.limit_amount'))
                    ->numeric()
                    ->minValue(0.01)
                    ->rule('gt:0')
                    ->required(),
                TextInput::make('currency')
                    ->label(__('budget.common.currency'))
                    ->default('UAH')
                    ->required()
                    ->alpha()
                    ->length(3)
                    ->dehydrateStateUsing(fn (?string $state): string => strtoupper(trim((string) $state)) ?: 'UAH'),
                TextInput::make('month')
                    ->label(__('budget.budgets.month'))
                    ->placeholder('2026-12')
                    ->helperText(__('budget.budgets.month_help'))
                    ->regex('/^\d{4}-(0[1-9]|1[0-2])$/')
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? trim((string) $state) : null),
                Toggle::make('share_with_family')
                    ->label(__('budget.family.share_with_family'))
                    ->helperText(__('budget.family.share_budget_help'))
                    ->formatStateUsing(fn (?Budget $record): bool => $record?->family_id !== null)
                    ->visible(function (?Budget $record): bool {
                        $access = app(FamilyAccessService::class);

                        if (! $access->canEditFamilyResources(auth()->id())) {
                            return false;
                        }

                        return $record === null || (int) $record->user_id === (int) auth()->id();
                    }),
                Toggle::make('is_active')
                    ->label(__('budget.budgets.is_active'))
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['category', 'user']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('category.name')
                    ->label(__('budget.categories.single'))
                    ->state(fn (Budget $record): ?string => $record->category?->display_name)
                    ->description(function (Budget $record): ?string {
                        if ($record->family_id === null) {
                            return null;
                        }

                        if ((int) $record->user_id !== (int) auth()->id()) {
                            return __('budget.family.shared_by', ['owner' => $record->user?->name ?? '']);
                        }

                        return __('budget.family.shared_badge');
                    })
                    ->searchable()
                    ->sortable(),
                TextColumn::make('amount')
                    ->label(__('budget.budgets.limit_amount'))
                    ->alignEnd()
                    ->extraCellAttributes(['class' => 'mur-sensitive'])
                    ->formatStateUsing(fn ($state, Budget $record): string => MoneyFormatter::format($state, $record->currency))
                    ->sortable(),
                TextColumn::make('month')
                    ->label(__('budget.budgets.month'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => filled($state) ? $state : __('budget.budgets.every_month'))
                    ->placeholder(__('budget.budgets.every_month')),
                IconColumn::make('is_active')
                    ->label(__('budget.budgets.is_active'))
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn (Budget $record): bool => static::canEdit($record))
                    ->mutateDataUsing(function (array $data, Budget $record): array {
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
                    ->visible(fn (Budget $record): bool => static::canDelete($record)),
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
            'index' => ManageBudgets::route('/'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('budget.budgets.plural');
    }

    public static function getModelLabel(): string
    {
        return __('budget.budgets.single');
    }

    public static function getPluralModelLabel(): string
    {
        return __('budget.budgets.plural');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('budget.common.planning');
    }

    public static function getEloquentQuery(): Builder
    {
        return app(FamilyAccessService::class)->accessibleBudgetsQuery(auth()->id());
    }

    public static function canEdit(Model $record): bool
    {
        if (! $record instanceof Budget) {
            return parent::canEdit($record);
        }

        return parent::canEdit($record)
            && app(FamilyAccessService::class)->canEditBudget(auth()->id(), $record);
    }

    public static function canDelete(Model $record): bool
    {
        if (! $record instanceof Budget) {
            return parent::canDelete($record);
        }

        return parent::canDelete($record)
            && app(FamilyAccessService::class)->canEditBudget(auth()->id(), $record);
    }
}

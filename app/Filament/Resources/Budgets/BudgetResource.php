<?php

namespace App\Filament\Resources\Budgets;

use App\Filament\Resources\Budgets\Pages\ManageBudgets;
use App\Models\Budget;
use App\Models\Category;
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
                        modifyQueryUsing: fn (Builder $query): Builder => $query
                            ->where('user_id', auth()->id())
                            ->where('type', 'expense'),
                    )
                    ->rule(fn (): Exists => Rule::exists('categories', 'id')
                        ->where('user_id', auth()->id())
                        ->where('type', 'expense'))
                    ->rule(function (Get $get, ?Budget $record): Unique {
                        $currency = strtoupper(trim((string) $get('currency'))) ?: 'UAH';
                        $month = filled($get('month')) ? trim((string) $get('month')) : null;

                        $rule = Rule::unique('budgets', 'category_id')
                            ->where('user_id', auth()->id())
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
                Toggle::make('is_active')
                    ->label(__('budget.budgets.is_active'))
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('category'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('category.name')
                    ->label(__('budget.categories.single'))
                    ->state(fn (Budget $record): ?string => $record->category?->display_name)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('amount')
                    ->label(__('budget.budgets.limit_amount'))
                    ->alignEnd()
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
        $userId = auth()->id();

        return parent::getEloquentQuery()->when(
            $userId,
            fn (Builder $query): Builder => $query->where('user_id', $userId),
            fn (Builder $query): Builder => $query->whereRaw('1 = 0'),
        );
    }
}

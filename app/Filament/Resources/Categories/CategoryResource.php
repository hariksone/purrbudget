<?php

namespace App\Filament\Resources\Categories;

use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Models\Category;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use UnitEnum;

class CategoryResource extends Resource
{
    protected static ?string $model = Category::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-tag';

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
                    ->options([
                        'expense' => __('budget.transaction_types.expense'),
                        'income' => __('budget.transaction_types.income'),
                    ])
                    ->default('expense')
                    ->required(),
                Select::make('parent_id')
                    ->label(__('budget.categories.parent_category'))
                    ->relationship(
                        'parent',
                        'name',
                        modifyQueryUsing: fn (Builder $query, ?Category $record): Builder => $query
                            ->where('user_id', auth()->id())
                            ->when(
                                $record !== null,
                                fn (Builder $parentQuery): Builder => $parentQuery->whereKeyNot($record->getKey()),
                            ),
                    )
                    ->rule(fn (?Category $record): Exists => Rule::exists('categories', 'id')
                        ->where('user_id', auth()->id())
                        ->when(
                            $record !== null,
                            fn (Exists $rule): Exists => $rule->whereNot('id', $record->getKey()),
                        ))
                    ->getOptionLabelFromRecordUsing(fn (Category $record): string => $record->display_name)
                    ->searchable()
                    ->preload(),
                TextInput::make('color')
                    ->label(__('budget.common.color'))
                    ->placeholder('#F59E0B')
                    ->maxLength(255),
                TextInput::make('icon')
                    ->label(__('budget.common.icon'))
                    ->placeholder('heroicon-o-banknotes')
                    ->maxLength(255),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('budget.categories.single'))
                    ->formatStateUsing(fn (string $state, Category $record): string => $record->display_name)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('type')
                    ->label(__('budget.common.type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'income'
                        ? __('budget.transaction_types.income')
                        : __('budget.transaction_types.expense')),
                TextColumn::make('parent.name')
                    ->label(__('budget.categories.parent'))
                    ->state(fn (Category $record): ?string => $record->parent?->display_name),
                TextColumn::make('color')
                    ->label(__('budget.common.color'))
                    ->badge(),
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
            'index' => ManageCategories::route('/'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('budget.categories.plural');
    }

    public static function getModelLabel(): string
    {
        return __('budget.categories.single');
    }

    public static function getPluralModelLabel(): string
    {
        return __('budget.categories.plural');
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
}

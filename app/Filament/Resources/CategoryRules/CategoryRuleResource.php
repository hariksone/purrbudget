<?php

namespace App\Filament\Resources\CategoryRules;

use App\Filament\Resources\CategoryRules\Pages\ManageCategoryRules;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Services\Categories\CategoryRuleMatcher;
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
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use UnitEnum;

class CategoryRuleResource extends Resource
{
    protected static ?string $model = CategoryRule::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('category_id')
                    ->label(__('budget.categories.single'))
                    ->relationship(
                        'category',
                        'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query->where('user_id', auth()->id()),
                    )
                    ->rule(fn (): Exists => Rule::exists('categories', 'id')->where('user_id', auth()->id()))
                    ->getOptionLabelFromRecordUsing(fn (Category $record): string => $record->display_name)
                    ->searchable()
                    ->preload()
                    ->required(),
                Select::make('transaction_type')
                    ->label(__('budget.common.type'))
                    ->placeholder(__('budget.category_rules.any_type'))
                    ->options([
                        'expense' => __('budget.transaction_types.expense'),
                        'income' => __('budget.transaction_types.income'),
                    ])
                    ->in(['expense', 'income']),
                TextInput::make('match_text')
                    ->label(__('budget.category_rules.match_text'))
                    ->helperText(__('budget.category_rules.match_text_help'))
                    ->placeholder('Glovo, Bolt Food')
                    ->maxLength(255)
                    ->required(fn (Get $get): bool => blank($get('mcc'))),
                TextInput::make('mcc')
                    ->label(__('budget.category_rules.mcc'))
                    ->helperText(__('budget.category_rules.mcc_help'))
                    ->placeholder('5411')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(9999)
                    ->required(fn (Get $get): bool => blank($get('match_text'))),
                TextInput::make('priority')
                    ->label(__('budget.category_rules.priority'))
                    ->helperText(__('budget.category_rules.priority_help'))
                    ->numeric()
                    ->integer()
                    ->default(10)
                    ->required(),
                Toggle::make('is_active')
                    ->label(__('budget.category_rules.is_active'))
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('category'))
            ->defaultSort('priority', 'desc')
            ->columns([
                TextColumn::make('category.name')
                    ->label(__('budget.categories.single'))
                    ->state(fn (CategoryRule $record): ?string => $record->category?->display_name)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('match_text')
                    ->label(__('budget.category_rules.match_text'))
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('mcc')
                    ->label(__('budget.category_rules.mcc'))
                    ->badge()
                    ->placeholder('—'),
                TextColumn::make('transaction_type')
                    ->label(__('budget.common.type'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'income' => __('budget.transaction_types.income'),
                        'expense' => __('budget.transaction_types.expense'),
                        default => __('budget.category_rules.any_type'),
                    }),
                TextColumn::make('priority')
                    ->label(__('budget.category_rules.priority'))
                    ->alignEnd()
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label(__('budget.category_rules.is_active'))
                    ->boolean(),
            ])
            ->recordActions([
                Action::make('applyRule')
                    ->label(__('budget.category_rules.apply_action'))
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->schema([
                        Toggle::make('only_uncategorized')
                            ->label(__('budget.category_rules.only_uncategorized'))
                            ->default(false),
                    ])
                    ->action(function (CategoryRule $record, array $data, CategoryRuleMatcher $matcher): void {
                        $updatedCount = $matcher->applyRulesToExistingTransactions(
                            (int) auth()->id(),
                            $record,
                            (bool) ($data['only_uncategorized'] ?? false),
                        );

                        Notification::make()
                            ->title(__('budget.category_rules.apply_success_title'))
                            ->body(__('budget.category_rules.apply_success_body', [
                                'count' => $updatedCount,
                            ]))
                            ->success()
                            ->send();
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
            'index' => ManageCategoryRules::route('/'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('budget.category_rules.plural');
    }

    public static function getModelLabel(): string
    {
        return __('budget.category_rules.single');
    }

    public static function getPluralModelLabel(): string
    {
        return __('budget.category_rules.plural');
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

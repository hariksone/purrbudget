<?php

namespace App\Filament\Resources\RecurringTransactions;

use App\Filament\Resources\RecurringTransactions\Pages\ManageRecurringTransactions;
use App\Models\Category;
use App\Models\RecurringTransaction;
use App\Services\Recurring\RecurringTransactionService;
use App\Support\MoneyFormatter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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

class RecurringTransactionResource extends Resource
{
    protected static ?string $model = RecurringTransaction::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-path-rounded-square';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label(__('budget.common.name'))
                    ->placeholder('Netflix / Оренда / Зарплата')
                    ->required()
                    ->maxLength(255),
                Select::make('type')
                    ->label(__('budget.common.type'))
                    ->options([
                        'expense' => __('budget.transaction_types.expense'),
                        'income' => __('budget.transaction_types.income'),
                        'transfer' => __('budget.transaction_types.transfer'),
                    ])
                    ->default('expense')
                    ->in(['expense', 'income', 'transfer'])
                    ->live()
                    ->required(),
                Select::make('account_id')
                    ->label(__('budget.accounts.single'))
                    ->relationship(
                        'account',
                        'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query->where('user_id', auth()->id()),
                    )
                    ->rule(fn (): Exists => Rule::exists('accounts', 'id')->where('user_id', auth()->id()))
                    ->searchable()
                    ->preload()
                    ->required(),
                Select::make('transfer_destination_account_id')
                    ->label(__('budget.transactions.destination_account'))
                    ->relationship(
                        'transferDestinationAccount',
                        'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query->where('user_id', auth()->id()),
                    )
                    ->rule(fn (): Exists => Rule::exists('accounts', 'id')->where('user_id', auth()->id()))
                    ->different('account_id')
                    ->searchable()
                    ->preload()
                    ->required(fn (Get $get): bool => $get('type') === 'transfer')
                    ->hidden(fn (Get $get): bool => $get('type') !== 'transfer'),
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
                    ->hidden(fn (Get $get): bool => $get('type') === 'transfer'),
                TextInput::make('amount')
                    ->label(__('budget.common.amount'))
                    ->numeric()
                    ->minValue(0.01)
                    ->rule('gt:0')
                    ->required(),
                Select::make('frequency')
                    ->label(__('budget.recurring.frequency'))
                    ->options([
                        'weekly' => __('budget.recurring.frequencies.weekly'),
                        'monthly' => __('budget.recurring.frequencies.monthly'),
                        'yearly' => __('budget.recurring.frequencies.yearly'),
                    ])
                    ->default('monthly')
                    ->in(['weekly', 'monthly', 'yearly'])
                    ->required(),
                TextInput::make('interval')
                    ->label(__('budget.recurring.interval'))
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(36)
                    ->default(1)
                    ->required(),
                DatePicker::make('next_run_at')
                    ->label(__('budget.recurring.next_run_at'))
                    ->default(now()->toDateString())
                    ->required(),
                Toggle::make('auto_create')
                    ->label(__('budget.recurring.auto_create'))
                    ->helperText(__('budget.recurring.auto_create_help'))
                    ->default(false),
                Toggle::make('is_active')
                    ->label(__('budget.recurring.is_active'))
                    ->default(true),
                Textarea::make('note')
                    ->label(__('budget.common.note'))
                    ->rows(2)
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['account', 'category', 'transferDestinationAccount']))
            ->defaultSort('next_run_at', 'asc')
            ->columns([
                TextColumn::make('name')
                    ->label(__('budget.common.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('account.name')
                    ->label(__('budget.accounts.single'))
                    ->sortable(),
                TextColumn::make('amount')
                    ->label(__('budget.common.amount'))
                    ->alignEnd()
                    ->extraCellAttributes(['class' => 'mur-sensitive'])
                    ->formatStateUsing(fn ($state, RecurringTransaction $record): string => MoneyFormatter::format($state, $record->account?->currency))
                    ->sortable(),
                TextColumn::make('frequency')
                    ->label(__('budget.recurring.frequency'))
                    ->badge()
                    ->formatStateUsing(fn (string $state, RecurringTransaction $record): string => ($record->interval > 1 ? "{$record->interval} × " : '').__("budget.recurring.frequencies.{$state}")),
                TextColumn::make('next_run_at')
                    ->label(__('budget.recurring.next_run_at'))
                    ->date('d.m.Y')
                    ->sortable(),
                IconColumn::make('auto_create')
                    ->label(__('budget.recurring.auto_create_short'))
                    ->boolean(),
                IconColumn::make('is_active')
                    ->label(__('budget.recurring.is_active'))
                    ->boolean(),
            ])
            ->recordActions([
                Action::make('recordNow')
                    ->label(__('budget.recurring.record_now'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(function (RecurringTransaction $record, RecurringTransactionService $service): void {
                        $service->recordTransaction($record);

                        Notification::make()
                            ->title(__('budget.recurring.recorded_title'))
                            ->body(__('budget.recurring.recorded_body', ['name' => $record->name]))
                            ->success()
                            ->send();
                    }),
                EditAction::make()
                    ->mutateDataUsing(function (array $data): array {
                        unset($data['user_id']);

                        if (($data['type'] ?? 'expense') !== 'transfer') {
                            $data['transfer_destination_account_id'] = null;
                        } else {
                            $data['category_id'] = null;
                        }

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
            'index' => ManageRecurringTransactions::route('/'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('budget.recurring.plural');
    }

    public static function getModelLabel(): string
    {
        return __('budget.recurring.single');
    }

    public static function getPluralModelLabel(): string
    {
        return __('budget.recurring.plural');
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

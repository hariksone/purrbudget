<?php

namespace App\Filament\Resources\Transactions;

use App\Filament\Resources\Transactions\Pages\CreateTransaction;
use App\Filament\Resources\Transactions\Pages\EditTransaction;
use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Models\Category;
use App\Models\Transaction;
use App\Support\MoneyFormatter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class TransactionResource extends Resource
{
    protected static ?string $model = Transaction::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    public static function getNavigationLabel(): string
    {
        return __('budget.transactions.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Hidden::make('type')
                    ->default(fn (): string => in_array(request()->string('type')->toString(), ['expense', 'income', 'transfer'], true)
                        ? request()->string('type')->toString()
                        : 'expense')
                    ->in(['expense', 'income', 'transfer'])
                    ->required(),
                Select::make('account_id')
                    ->label(__('budget.accounts.single'))
                    ->disabled(fn (?Transaction $record, string $operation): bool => static::hasLockedMonobankFields($record, $operation))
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
                    ->disabled(fn (?Transaction $record, string $operation): bool => static::hasLockedMonobankFields($record, $operation))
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
                    ->preload(),
                TextInput::make('amount')
                    ->label(__('budget.common.amount'))
                    ->disabled(fn (?Transaction $record, string $operation): bool => static::hasLockedMonobankFields($record, $operation))
                    ->numeric()
                    ->minValue(0.01)
                    ->rule('gt:0')
                    ->required(),
                DateTimePicker::make('happened_at')
                    ->label(__('budget.common.date'))
                    ->disabled(fn (?Transaction $record, string $operation): bool => static::hasLockedMonobankFields($record, $operation))
                    ->default(now())
                    ->required(),
                Textarea::make('note')
                    ->label(__('budget.common.note'))
                    ->rows(3)
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['account', 'category', 'author', 'transferDestinationAccount']))
            ->defaultSort('happened_at', 'desc')
            ->columns([
                Stack::make([
                    TextColumn::make('timeline_amount')
                        ->state(fn (Transaction $record): string => static::formatTimelineAmount($record))
                        ->weight(fn (Transaction $record): FontWeight => $record->type === 'transfer' ? FontWeight::Medium : FontWeight::Bold)
                        ->size('medium')
                        ->color(fn (Transaction $record): string => static::timelineAmountColor($record)),
                    TextColumn::make('timeline_context')
                        ->state(fn (Transaction $record): string => static::formatTimelineContent($record))
                        ->size('small')
                        ->color('gray'),
                ]),
            ])
            ->defaultGroup(
                Group::make('happened_at')
                    ->date()
                    ->orderQueryUsing(fn (Builder $query): Builder => $query->orderByDesc('happened_at'))
            )
            ->recordActions([
                Action::make('edit')
                    ->label(__('budget.common.edit'))
                    ->icon('heroicon-m-pencil-square')
                    ->url(fn (Transaction $record): string => static::getUrl('edit', ['record' => $record])),
            ])
            ->emptyStateHeading(__('budget.transactions.empty_heading'))
            ->emptyStateDescription(__('budget.transactions.empty_description'))
            ->recordUrl(fn (Transaction $record): string => static::getUrl('edit', ['record' => $record]))
            ->paginated([15])
            ->asTimeline();
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageTransactions::route('/'),
            'create' => CreateTransaction::route('/create'),
            'edit' => EditTransaction::route('/{record}/edit'),
        ];
    }

    public static function getModelLabel(): string
    {
        return __('budget.transactions.single');
    }

    public static function getPluralModelLabel(): string
    {
        return __('budget.transactions.plural');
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

    public static function canDelete(Model $record): bool
    {
        if (! $record instanceof Transaction) {
            return parent::canDelete($record);
        }

        return parent::canDelete($record) && ! static::belongsToConnectedMonobankAccount($record);
    }

    protected static function formatTimelineAmount(Transaction $transaction): string
    {
        $amount = MoneyFormatter::format($transaction->amount, $transaction->account?->currency);

        return match ($transaction->type) {
            'income' => '+'.$amount,
            'expense' => '-'.$amount,
            default => $amount,
        };
    }

    protected static function timelineAmountColor(Transaction $transaction): string
    {
        return match ($transaction->type) {
            'income' => 'success',
            'expense' => 'danger',
            default => 'slate',
        };
    }

    protected static function formatTimelineContent(Transaction $transaction): string
    {
        $parts = [
            $transaction->happened_at->format('H:i'),
            $transaction->account?->name ?? __('budget.transactions.without_account'),
        ];

        if ($transaction->type === 'transfer') {
            $parts[] = '→ '.($transaction->transferDestinationAccount?->name ?? __('budget.common.not_specified'));
        } else {
            $parts[] = $transaction->category?->display_name ?? __('budget.categories.without_category');
        }

        if (filled($transaction->note)) {
            $parts[] = $transaction->note;
        }

        return implode(' · ', $parts);
    }

    public static function hasLockedMonobankFields(?Transaction $transaction, string $operation): bool
    {
        return $operation === 'edit' && $transaction?->external_source === 'monobank';
    }

    public static function belongsToConnectedMonobankAccount(?Transaction $transaction): bool
    {
        if (! $transaction instanceof Transaction) {
            return false;
        }

        return ($transaction->account?->sync_source ?? $transaction->account()->value('sync_source')) === 'monobank';
    }
}

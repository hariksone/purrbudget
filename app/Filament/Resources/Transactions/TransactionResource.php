<?php

namespace App\Filament\Resources\Transactions;

use App\Filament\Resources\Transactions\Pages\CreateTransaction;
use App\Filament\Resources\Transactions\Pages\EditTransaction;
use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Categories\CategoryRuleMatcher;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use App\Services\Transactions\TransactionFilterService;
use App\Support\MoneyFormatter;
use BackedEnum;
use Carbon\Carbon;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\In;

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
            ->components(static::formComponents());
    }

    /**
     * @return array<int, Component>
     */
    public static function formComponents(): array
    {
        return [
            ToggleButtons::make('type')
                ->hiddenLabel()
                ->options([
                    'expense' => __('budget.transaction_types.expense'),
                    'income' => __('budget.transaction_types.income'),
                    'transfer' => __('budget.transaction_types.transfer'),
                ])
                ->icons([
                    'expense' => 'heroicon-m-minus-circle',
                    'income' => 'heroicon-m-plus-circle',
                    'transfer' => 'heroicon-m-arrows-right-left',
                ])
                ->colors([
                    'expense' => 'danger',
                    'income' => 'success',
                    'transfer' => 'gray',
                ])
                ->grouped()
                ->fullWidth()
                ->default(fn (): string => in_array(request()->string('type')->toString(), ['expense', 'income', 'transfer'], true)
                    ? request()->string('type')->toString()
                    : 'expense')
                ->disabled(fn (?Transaction $record = null, ?string $operation = null): bool => static::hasLockedMonobankFields($record, $operation))
                ->live()
                ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                    if ($state === 'transfer') {
                        $set('category_id', null);

                        return;
                    }

                    $categoryId = $get('category_id');

                    if (filled($categoryId) && in_array($state, ['expense', 'income'], true)) {
                        $categoryType = Category::query()->whereKey((int) $categoryId)->value('type');

                        if ($categoryType !== null && $categoryType !== $state) {
                            $set('category_id', null);
                        }
                    }
                })
                ->in(['expense', 'income', 'transfer'])
                ->required()
                ->columnSpanFull(),
            TextInput::make('amount')
                ->label(__('budget.common.amount'))
                ->autofocus()
                ->disabled(fn (?Transaction $record = null, ?string $operation = null): bool => static::hasLockedMonobankFields($record, $operation))
                ->numeric()
                ->minValue(0.01)
                ->rule('gt:0')
                ->extraInputAttributes([
                    'inputmode' => 'decimal',
                    'step' => '0.01',
                    'placeholder' => '0.00',
                    'class' => 'mur-amount-input',
                ])
                ->suffix(fn (Get $get): string => static::accountCurrencyFor($get('account_id')))
                ->live(onBlur: true)
                ->required(),
            Select::make('account_id')
                ->label(__('budget.accounts.single'))
                ->disabled(fn (?Transaction $record = null, ?string $operation = null): bool => static::hasLockedMonobankFields($record, $operation))
                ->default(fn (): ?int => static::defaultAccountId())
                ->options(fn (?Transaction $record = null): array => static::writableAccountOptions($record?->account_id))
                ->rule(fn (?Transaction $record = null): In => Rule::in(
                    array_keys(static::writableAccountOptions($record?->account_id)),
                ))
                ->searchable()
                ->live()
                ->required(),
            Select::make('transfer_destination_account_id')
                ->label(__('budget.transactions.destination_account'))
                ->disabled(fn (?Transaction $record = null, ?string $operation = null): bool => static::hasLockedMonobankFields($record, $operation))
                ->options(fn (?Transaction $record = null): array => static::writableAccountOptions($record?->transfer_destination_account_id))
                ->rule(fn (?Transaction $record = null): In => Rule::in(
                    array_keys(static::writableAccountOptions($record?->transfer_destination_account_id)),
                ))
                ->different('account_id')
                ->searchable()
                ->live()
                ->required(fn (Get $get): bool => $get('type') === 'transfer')
                ->hidden(fn (Get $get): bool => $get('type') !== 'transfer'),
            TextInput::make('destination_amount')
                ->label(__('budget.transactions.destination_amount'))
                ->helperText(fn (Get $get): ?string => static::crossCurrencyHint($get))
                ->disabled(fn (?Transaction $record = null, ?string $operation = null): bool => static::hasLockedMonobankFields($record, $operation))
                ->numeric()
                ->minValue(0.01)
                ->rule('gt:0')
                ->extraInputAttributes([
                    'inputmode' => 'decimal',
                    'step' => '0.01',
                    'placeholder' => '0.00',
                ])
                ->suffix(fn (Get $get): string => static::accountCurrencyFor($get('transfer_destination_account_id')))
                ->required(fn (Get $get): bool => static::isCrossCurrencyTransfer($get))
                ->visible(fn (Get $get): bool => static::isCrossCurrencyTransfer($get)),
            Select::make('category_id')
                ->label(__('budget.categories.single'))
                ->options(fn (Get $get, ?Transaction $record = null): array => static::categoryOptionsForType($get('type'), $record))
                ->rule(function (?Transaction $record = null): Exists {
                    $rule = Rule::exists('categories', 'id');

                    if ($record === null || (int) $record->user_id === (int) auth()->id()) {
                        $rule->where('user_id', auth()->id());
                    } else {
                        $rule->whereIn('user_id', [auth()->id(), $record->user_id]);
                    }

                    return $rule;
                })
                ->searchable()
                ->hidden(fn (Get $get): bool => $get('type') === 'transfer'),
            TextInput::make('note')
                ->label(__('budget.common.note'))
                ->placeholder(__('budget.transactions.note_placeholder'))
                ->maxLength(255),
            DateTimePicker::make('happened_at')
                ->label(__('budget.common.date'))
                ->disabled(fn (?Transaction $record = null, ?string $operation = null): bool => static::hasLockedMonobankFields($record, $operation))
                ->default(fn () => now())
                ->required(),
            Toggle::make('exclude_from_analytics')
                ->label(__('budget.transactions.exclude_from_analytics'))
                ->helperText(__('budget.transactions.exclude_from_analytics_help'))
                ->default(false)
                ->hidden(fn (Get $get): bool => $get('type') === 'transfer')
                ->columnSpanFull(),
        ];
    }

    public static function makeQuickCreateAction(?Closure $afterCreate = null): Action
    {
        return Action::make('createTransaction')
            ->label(__('budget.transactions.add_short'))
            ->icon('heroicon-m-plus')
            ->color('primary')
            ->extraAttributes(['class' => 'mur-hide-mobile-quick-add'])
            ->modalHeading(__('budget.transactions.add_action'))
            ->modalSubmitActionLabel(__('budget.common.save'))
            ->modalWidth(Width::Large)
            ->schema(static::formComponents())
            ->action(function (array $data) use ($afterCreate): void {
                $transaction = Transaction::query()->create(static::prepareCreateData($data));

                Notification::make()
                    ->title(__('budget.transactions.created_notification'))
                    ->success()
                    ->send();

                if ($afterCreate !== null) {
                    $afterCreate($transaction);
                }
            });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function prepareCreateData(array $data): array
    {
        $actorId = auth()->id();
        $accountOwnerId = isset($data['account_id'])
            ? Account::query()->whereKey($data['account_id'])->value('user_id')
            : null;

        $data['user_id'] = $accountOwnerId ?? $actorId;
        $data['created_by'] = $actorId;

        if (($data['type'] ?? 'expense') === 'transfer') {
            $data['category_id'] = null;
        } else {
            $data['transfer_destination_account_id'] = null;
            $data['destination_amount'] = null;
        }

        return $data;
    }

    public static function defaultAccountId(): ?int
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $writableActiveIds = app(FamilyAccessService::class)
            ->writableAccountsQuery($user)
            ->where('is_archived', false)
            ->orderByRaw('CASE WHEN sync_source IS NULL THEN 0 ELSE 1 END')
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($writableActiveIds === []) {
            return null;
        }

        $lastUsedAccountId = Transaction::query()
            ->where('created_by', $user->getKey())
            ->whereIn('account_id', $writableActiveIds)
            ->latest('id')
            ->value('account_id');

        if (is_numeric($lastUsedAccountId)) {
            return (int) $lastUsedAccountId;
        }

        if ($user->telegram_default_account_id !== null && in_array((int) $user->telegram_default_account_id, $writableActiveIds, true)) {
            return (int) $user->telegram_default_account_id;
        }

        return $writableActiveIds[0];
    }

    /**
     * @return array<int, string>
     */
    protected static function writableAccountOptions(?int $includeAccountId = null): array
    {
        $accounts = app(FamilyAccessService::class)
            ->writableAccountsQuery(auth()->id())
            ->where(function (Builder $query) use ($includeAccountId): void {
                $query->where('is_archived', false);

                if ($includeAccountId !== null) {
                    $query->orWhereKey($includeAccountId);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name', 'currency']);

        return $accounts
            ->mapWithKeys(static fn (Account $account): array => [
                (int) $account->getKey() => $account->name,
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    protected static function categoryOptionsForType(?string $type, ?Transaction $record = null): array
    {
        $query = Category::query()
            ->where(function (Builder $catQuery) use ($record): void {
                $catQuery->where('user_id', auth()->id());

                if ($record?->category_id !== null) {
                    $catQuery->orWhereKey($record->category_id);
                }
            });

        if (in_array($type, ['expense', 'income'], true)) {
            $query->where(function (Builder $typeQuery) use ($type, $record): void {
                $typeQuery->where('type', $type);

                if ($record?->category_id !== null) {
                    $typeQuery->orWhereKey($record->category_id);
                }
            });
        }

        return $query
            ->orderBy('name')
            ->get()
            ->mapWithKeys(static fn (Category $category): array => [
                (int) $category->getKey() => $category->display_name,
            ])
            ->all();
    }

    protected static function accountCurrencyFor(mixed $accountId): string
    {
        if (blank($accountId)) {
            $user = auth()->user();

            return $user instanceof User ? $user->preferredBaseCurrency() : 'UAH';
        }

        $currency = app(FamilyAccessService::class)
            ->accessibleAccountsQuery(auth()->id())
            ->whereKey((int) $accountId)
            ->value('currency');

        return strtoupper((string) ($currency ?: 'UAH'));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['account', 'category', 'author', 'transferDestinationAccount']))
            ->defaultSort('happened_at', 'desc')
            ->columns([
                ViewColumn::make('transaction_row')
                    ->view('filament.tables.columns.transaction-timeline-row')
                    ->searchable(
                        query: fn (Builder $query, string $search): Builder => app(TransactionFilterService::class)->applySearch($query, $search),
                    ),
            ])
            ->searchPlaceholder(__('budget.transactions.search_placeholder'))
            ->filters([
                SelectFilter::make('scope')
                    ->label(__('budget.family.scope_label'))
                    ->options([
                        'all' => __('budget.family.scopes.all'),
                        'mine' => __('budget.family.scopes.mine'),
                        'family' => __('budget.family.scopes.family'),
                    ])
                    ->visible(fn (): bool => app(FamilyAccessService::class)->familyIdFor(auth()->id()) !== null)
                    ->query(function (Builder $query, array $data): Builder {
                        $scope = $data['value'] ?? null;

                        if (! in_array($scope, ['mine', 'family'], true) || ! auth()->id()) {
                            return $query;
                        }

                        return app(TransactionFilterService::class)->apply($query, (int) auth()->id(), [
                            'scope' => $scope,
                        ]);
                    }),
                SelectFilter::make('type')
                    ->label(__('budget.common.type'))
                    ->options([
                        'expense' => __('budget.transaction_types.expense'),
                        'income' => __('budget.transaction_types.income'),
                        'transfer' => __('budget.transaction_types.transfer'),
                    ]),
                SelectFilter::make('account_id')
                    ->label(__('budget.accounts.single'))
                    ->options(fn (): array => app(FamilyAccessService::class)
                        ->accessibleAccountsQuery(auth()->id())
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null) || ! auth()->id()) {
                            return $query;
                        }

                        return app(TransactionFilterService::class)->apply($query, (int) auth()->id(), [
                            'account_id' => (int) $data['value'],
                        ]);
                    }),
                SelectFilter::make('category_id')
                    ->label(__('budget.categories.single'))
                    ->options(fn (): array => app(FamilyAccessService::class)->filterCategoryOptions(auth()->id()))
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null) || ! auth()->id()) {
                            return $query;
                        }

                        return app(TransactionFilterService::class)->apply($query, (int) auth()->id(), [
                            'category_id' => (int) $data['value'],
                        ]);
                    }),
                Filter::make('uncategorized')
                    ->label(__('budget.transactions.filter_uncategorized'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query
                        ->whereNull('transactions.category_id')
                        ->where('transactions.type', '!=', 'transfer')),
                SelectFilter::make('analytics')
                    ->label(__('budget.transactions.filter_analytics'))
                    ->options([
                        'included' => __('budget.transactions.filter_analytics_included'),
                        'excluded' => __('budget.transactions.filter_analytics_excluded'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'included' => $query->where('transactions.exclude_from_analytics', false),
                            'excluded' => $query->where('transactions.exclude_from_analytics', true),
                            default => $query,
                        };
                    }),
                Filter::make('period')
                    ->label(__('budget.transactions.filter_period'))
                    ->schema([
                        DatePicker::make('date_from')
                            ->label(__('budget.dashboard.date_from')),
                        DatePicker::make('date_to')
                            ->label(__('budget.dashboard.date_to')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $timezone = FilamentTimezone::get();

                        return $query
                            ->when(
                                filled($data['date_from'] ?? null),
                                fn (Builder $dateQuery): Builder => $dateQuery->where(
                                    'transactions.happened_at',
                                    '>=',
                                    Carbon::parse((string) $data['date_from'], $timezone)->startOfDay()->utc(),
                                ),
                            )
                            ->when(
                                filled($data['date_to'] ?? null),
                                fn (Builder $dateQuery): Builder => $dateQuery->where(
                                    'transactions.happened_at',
                                    '<=',
                                    Carbon::parse((string) $data['date_to'], $timezone)->endOfDay()->utc(),
                                ),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['date_from'] ?? null)) {
                            $indicators[] = Indicator::make(__('budget.dashboard.date_from').': '.$data['date_from'])
                                ->removeField('date_from');
                        }

                        if (filled($data['date_to'] ?? null)) {
                            $indicators[] = Indicator::make(__('budget.dashboard.date_to').': '.$data['date_to'])
                                ->removeField('date_to');
                        }

                        return $indicators;
                    }),
            ])
            ->defaultGroup(
                Group::make('happened_at')
                    ->getKeyFromRecordUsing(fn (Transaction $record): string => $record->happened_at
                        ->copy()
                        ->timezone(FilamentTimezone::get())
                        ->toDateString())
                    ->getTitleFromRecordUsing(function (Transaction $record) use ($table): HtmlString {
                        $timezone = FilamentTimezone::get();
                        $date = $record->happened_at->copy()->timezone($timezone);
                        $today = now($timezone);
                        $dateLabel = $date->year !== $today->year
                            ? $date->translatedFormat('j M Y')
                            : $date->translatedFormat('j M');

                        if ($date->isSameDay($today)) {
                            $label = __('budget.common.today').' · '.$dateLabel;
                        } elseif ($date->isSameDay($today->copy()->subDay())) {
                            $label = __('budget.common.yesterday').' · '.$dateLabel;
                        } else {
                            $label = mb_ucfirst($date->translatedFormat('l')).' · '.$dateLabel;
                        }

                        $totalsHtml = '';
                        $livewire = $table->getLivewire();

                        if ($livewire instanceof ManageTransactions) {
                            $dayTotals = $livewire->getDailySummaryForDate($date->toDateString());
                            $parts = [];

                            if ($dayTotals['income'] > 0) {
                                $parts[] = '<span class="mur-day-header__amount--income">+'.e(MoneyFormatter::format($dayTotals['income'], $dayTotals['currency'])).'</span>';
                            }

                            if ($dayTotals['expense'] > 0) {
                                $parts[] = '<span class="mur-day-header__amount--expense">-'.e(MoneyFormatter::format($dayTotals['expense'], $dayTotals['currency'])).'</span>';
                            }

                            if ($parts !== []) {
                                $totalsHtml = '<span class="mur-day-header__totals">'.implode('', $parts).'</span>';
                            }
                        }

                        return new HtmlString(
                            '<span class="mur-day-header"><span>'.e($label).'</span>'.$totalsHtml.'</span>'
                        );
                    })
                    ->orderQueryUsing(fn (Builder $query): Builder => $query->orderByDesc('happened_at'))
            )
            ->recordActions([
                Action::make('quickCategory')
                    ->label(__('budget.transactions.quick_category_action'))
                    ->icon('heroicon-m-tag')
                    ->visible(fn (Transaction $record): bool => $record->type !== 'transfer' && static::canEdit($record))
                    ->modalHeading(__('budget.transactions.quick_category_action'))
                    ->modalSubmitActionLabel(__('budget.common.save'))
                    ->modalWidth(Width::Small)
                    ->fillForm(fn (Transaction $record): array => [
                        'category_id' => $record->category_id,
                    ])
                    ->schema(fn (Transaction $record): array => [
                        Select::make('category_id')
                            ->label(__('budget.categories.single'))
                            ->options(fn (): array => static::categoryOptionsForType($record->type, $record))
                            ->rule(function () use ($record): Exists {
                                $rule = Rule::exists('categories', 'id');

                                if ((int) $record->user_id === (int) auth()->id()) {
                                    $rule->where('user_id', auth()->id());
                                } else {
                                    $rule->whereIn('user_id', [auth()->id(), $record->user_id]);
                                }

                                return $rule;
                            })
                            ->searchable(),
                    ])
                    ->action(function (Transaction $record, array $data): void {
                        $categoryId = filled($data['category_id'] ?? null) ? (int) $data['category_id'] : null;

                        if ($categoryId !== null) {
                            $selectedCategory = Category::query()->find($categoryId);

                            if ($selectedCategory instanceof Category) {
                                $categoryId = (int) app(FamilyAccessService::class)
                                    ->resolveEquivalentCategoryForOwner((int) $record->user_id, $selectedCategory)
                                    ->getKey();
                            }
                        }

                        $record->forceFill([
                            'category_id' => $categoryId,
                        ])->save();

                        Notification::make()
                            ->title(__('budget.transactions.quick_category_saved'))
                            ->success()
                            ->send();
                    }),
                Action::make('createRule')
                    ->label(__('budget.transactions.create_rule_action'))
                    ->icon('heroicon-m-sparkles')
                    ->visible(fn (Transaction $record): bool => $record->type !== 'transfer' && static::canEdit($record))
                    ->modalHeading(__('budget.transactions.create_rule_heading'))
                    ->modalSubmitActionLabel(__('budget.common.save'))
                    ->modalWidth(Width::Medium)
                    ->fillForm(function (Transaction $record): array {
                        $payload = is_array($record->external_payload) ? $record->external_payload : [];
                        $matchText = trim((string) ($payload['description'] ?? $record->note ?? ''));
                        $mcc = isset($payload['mcc']) && is_numeric($payload['mcc']) ? (int) $payload['mcc'] : null;

                        $defaultCategoryId = null;

                        if ($record->category_id !== null) {
                            $ownedCategoryId = Category::query()
                                ->where('user_id', auth()->id())
                                ->whereKey($record->category_id)
                                ->value('id');

                            if ($ownedCategoryId !== null) {
                                $defaultCategoryId = (int) $ownedCategoryId;
                            } elseif (filled($record->category?->system_key)) {
                                $mappedId = Category::query()
                                    ->where('user_id', auth()->id())
                                    ->where('system_key', $record->category->system_key)
                                    ->value('id');
                                $defaultCategoryId = $mappedId !== null ? (int) $mappedId : null;
                            }
                        }

                        return [
                            'category_id' => $defaultCategoryId,
                            'match_text' => $matchText !== '' ? $matchText : null,
                            'mcc' => $mcc,
                            'apply_existing' => true,
                        ];
                    })
                    ->schema(fn (Transaction $record): array => [
                        Select::make('category_id')
                            ->label(__('budget.categories.single'))
                            ->options(fn (): array => static::categoryOptionsForType($record->type))
                            ->rule(fn (): Exists => Rule::exists('categories', 'id')->where('user_id', auth()->id()))
                            ->searchable()
                            ->required(),
                        TextInput::make('match_text')
                            ->label(__('budget.category_rules.match_text'))
                            ->helperText(__('budget.category_rules.match_text_help'))
                            ->maxLength(255)
                            ->requiredWithout('mcc'),
                        TextInput::make('mcc')
                            ->label(__('budget.category_rules.mcc'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(9999)
                            ->requiredWithout('match_text'),
                        Toggle::make('apply_existing')
                            ->label(__('budget.transactions.create_rule_apply_existing'))
                            ->default(true),
                    ])
                    ->action(function (Transaction $record, array $data): void {
                        $userId = (int) auth()->id();

                        $rule = CategoryRule::query()->create([
                            'user_id' => $userId,
                            'category_id' => (int) $data['category_id'],
                            'transaction_type' => $record->type,
                            'match_text' => filled($data['match_text'] ?? null) ? trim((string) $data['match_text']) : null,
                            'mcc' => filled($data['mcc'] ?? null) ? (int) $data['mcc'] : null,
                            'priority' => 100,
                            'is_active' => true,
                        ]);

                        $updatedCount = 0;

                        if (! empty($data['apply_existing'])) {
                            $updatedCount = app(CategoryRuleMatcher::class)
                                ->applyRulesToExistingTransactions($userId, $rule, onlyUncategorized: false);
                        }

                        if ((int) $record->category_id !== (int) $rule->category_id) {
                            $record->forceFill(['category_id' => $rule->category_id])->save();
                            $updatedCount = max($updatedCount, 1);
                        }

                        Notification::make()
                            ->title(__('budget.transactions.create_rule_saved_title'))
                            ->body(__('budget.transactions.create_rule_saved_body', ['count' => $updatedCount]))
                            ->success()
                            ->send();
                    }),
                Action::make('toggleAnalyticsExclusion')
                    ->label(fn (Transaction $record): string => $record->exclude_from_analytics
                        ? __('budget.transactions.include_action')
                        : __('budget.transactions.exclude_action'))
                    ->icon(fn (Transaction $record): string => $record->exclude_from_analytics
                        ? 'heroicon-m-eye'
                        : 'heroicon-m-eye-slash')
                    ->visible(fn (Transaction $record): bool => $record->type !== 'transfer' && static::canEdit($record))
                    ->action(function (Transaction $record): void {
                        $nextState = ! (bool) $record->exclude_from_analytics;
                        $record->forceFill(['exclude_from_analytics' => $nextState])->save();

                        Notification::make()
                            ->title($nextState
                                ? __('budget.transactions.excluded_notification')
                                : __('budget.transactions.included_notification'))
                            ->success()
                            ->send();
                    }),
                Action::make('edit')
                    ->label(__('budget.common.edit'))
                    ->icon('heroicon-m-pencil-square')
                    ->visible(fn (Transaction $record): bool => static::canEdit($record))
                    ->url(fn (Transaction $record): string => static::getUrl('edit', ['record' => $record])),
            ])
            ->emptyStateHeading(__('budget.transactions.empty_heading'))
            ->emptyStateDescription(__('budget.transactions.empty_description'))
            ->recordUrl(fn (Transaction $record): ?string => static::canEdit($record)
                ? static::getUrl('edit', ['record' => $record])
                : null)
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
        return app(FamilyAccessService::class)->accessibleTransactionsQuery(auth()->id());
    }

    public static function canEdit(Model $record): bool
    {
        if (! $record instanceof Transaction) {
            return parent::canEdit($record);
        }

        return parent::canEdit($record)
            && app(FamilyAccessService::class)->canEditTransaction(auth()->id(), $record);
    }

    public static function canDelete(Model $record): bool
    {
        if (! $record instanceof Transaction) {
            return parent::canDelete($record);
        }

        if (! parent::canDelete($record) || static::belongsToConnectedMonobankAccount($record)) {
            return false;
        }

        $userId = auth()->id();

        return $userId === null
            || app(FamilyAccessService::class)->canEditTransaction($userId, $record);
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
            $transaction->happened_at->copy()->timezone(FilamentTimezone::get())->format('H:i'),
            $transaction->account?->name ?? __('budget.transactions.without_account'),
        ];

        if ($transaction->type === 'transfer') {
            $destinationLabel = '→ '.($transaction->transferDestinationAccount?->name ?? __('budget.common.not_specified'));

            if ($transaction->destination_amount !== null) {
                $destinationLabel .= ' (+'.MoneyFormatter::format(
                    $transaction->destination_amount,
                    $transaction->transferDestinationAccount?->currency,
                ).')';
            }

            $parts[] = $destinationLabel;
        } else {
            $parts[] = $transaction->category?->display_name ?? __('budget.categories.without_category');
        }

        if ($transaction->account?->family_id !== null && $transaction->author !== null) {
            $parts[] = $transaction->author->name;
        }

        if (filled($transaction->note)) {
            $parts[] = $transaction->note;
        }

        return implode(' · ', $parts);
    }

    public static function hasLockedMonobankFields(?Transaction $transaction, ?string $operation = null): bool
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

    public static function isCrossCurrencyTransfer(Get $get): bool
    {
        if ($get('type') !== 'transfer') {
            return false;
        }

        $sourceId = $get('account_id');
        $destinationId = $get('transfer_destination_account_id');

        if (blank($sourceId) || blank($destinationId) || (int) $sourceId === (int) $destinationId) {
            return false;
        }

        $currencies = app(FamilyAccessService::class)
            ->accessibleAccountsQuery(auth()->id())
            ->whereIn('id', [(int) $sourceId, (int) $destinationId])
            ->pluck('currency', 'id');

        $sourceCurrency = strtoupper((string) ($currencies[(int) $sourceId] ?? ''));
        $destinationCurrency = strtoupper((string) ($currencies[(int) $destinationId] ?? ''));

        return $sourceCurrency !== '' && $destinationCurrency !== '' && $sourceCurrency !== $destinationCurrency;
    }

    protected static function crossCurrencyHint(Get $get): ?string
    {
        if (! static::isCrossCurrencyTransfer($get)) {
            return null;
        }

        $sourceId = (int) $get('account_id');
        $destinationId = (int) $get('transfer_destination_account_id');
        $amount = (float) ($get('amount') ?? 0);

        $currencies = app(FamilyAccessService::class)
            ->accessibleAccountsQuery(auth()->id())
            ->whereIn('id', [$sourceId, $destinationId])
            ->pluck('currency', 'id');

        $sourceCurrency = strtoupper((string) ($currencies[$sourceId] ?? 'UAH'));
        $destinationCurrency = strtoupper((string) ($currencies[$destinationId] ?? 'UAH'));

        if ($amount <= 0) {
            return __('budget.transactions.destination_amount_help', ['currency' => $destinationCurrency]);
        }

        $estimated = app(CurrencyExchangeService::class)->convert($amount, $sourceCurrency, $destinationCurrency);

        if ($estimated === null) {
            return __('budget.transactions.destination_amount_help', ['currency' => $destinationCurrency]);
        }

        return __('budget.transactions.destination_amount_estimated', [
            'amount' => MoneyFormatter::format($estimated, $destinationCurrency),
        ]);
    }
}

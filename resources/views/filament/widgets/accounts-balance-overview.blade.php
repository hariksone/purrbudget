<x-filament-widgets::widget>
    <style>
        .mur-accounts-widget {
            border: 1px solid var(--mur-border, rgba(28, 25, 23, 0.08));
            border-radius: var(--mur-radius, 20px);
            padding: 20px;
            background: var(--mur-surface, #ffffff);
            box-shadow: var(--mur-shadow, 0 1px 2px rgba(0, 0, 0, 0.03));
        }

        .mur-accounts-widget__header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 16px;
        }

        .mur-accounts-widget__title {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: -0.02em;
            color: var(--mur-text, #1c1917);
        }

        .mur-accounts-widget__subtitle {
            margin: 4px 0 0;
            font-size: 13px;
            line-height: 1.45;
            color: var(--mur-muted, #78716c);
        }

        .mur-accounts-widget__count {
            display: inline-flex;
            align-items: center;
            border: 1px solid var(--mur-border, rgba(28, 25, 23, 0.08));
            border-radius: 999px;
            padding: 5px 12px;
            font-size: 12px;
            font-weight: 600;
            color: var(--mur-muted, #57534e);
            background: var(--mur-surface-soft, #fafaf7);
        }

        .mur-accounts-widget__empty {
            margin-top: 16px;
            border: 1px dashed var(--mur-border, rgba(28, 25, 23, 0.16));
            border-radius: 16px;
            padding: 24px 18px;
            font-size: 14px;
            color: var(--mur-muted, #78716c);
            background: var(--mur-surface-soft, #fafaf7);
        }

        .mur-accounts-widget__grid {
            margin-top: 16px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 12px;
        }

        .mur-accounts-widget__card {
            border: 1px solid var(--mur-border, rgba(28, 25, 23, 0.08));
            border-radius: 16px;
            padding: 16px;
            background: var(--mur-surface-soft, #fafaf7);
            transition: border-color 140ms ease, transform 140ms ease, background-color 140ms ease;
        }

        .mur-accounts-widget__card:hover {
            border-color: var(--mur-border-strong, rgba(77, 124, 63, 0.4));
            background: var(--mur-surface-hover, #f2f5ee);
            transform: translateY(-1px);
        }

        .mur-accounts-widget__row {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
        }

        .mur-accounts-widget__identity {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            min-width: 0;
            flex: 1 1 auto;
        }

        .mur-accounts-widget__type-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 36px;
            height: 36px;
            flex-shrink: 0;
            border-radius: 12px;
            color: var(--mur-brand, #4d7c3f);
            background: var(--mur-brand-soft, rgba(77, 124, 63, 0.12));
        }

        .mur-accounts-widget__type-icon svg {
            width: 18px;
            height: 18px;
        }

        .mur-accounts-widget__name {
            display: block;
            margin: 0;
            font-size: 14px;
            font-weight: 700;
            color: var(--mur-text, #1c1917);
            text-decoration: none;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .mur-accounts-widget__name:hover {
            color: var(--mur-brand, #4d7c3f);
        }

        .mur-accounts-widget__badges {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-top: 8px;
        }

        .mur-accounts-widget__badge {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            padding: 4px 9px;
            font-size: 11px;
            font-weight: 600;
            line-height: 1.1;
            color: var(--mur-muted, #57534e);
            background: rgba(120, 113, 108, 0.12);
        }

        .mur-accounts-widget__badge--family {
            color: #166534;
            background: #dcfce7;
        }

        .dark .mur-accounts-widget__badge--family {
            color: #86efac;
            background: rgba(34, 197, 94, 0.16);
        }

        .mur-accounts-widget__sync-status {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-top: 10px;
        }

        .mur-accounts-widget__sync-state {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            max-width: 100%;
            border-radius: 999px;
            padding: 4px 10px;
            font-size: 11px;
            font-weight: 600;
            line-height: 1.3;
            color: var(--mur-muted, #57534e);
            background: rgba(120, 113, 108, 0.12);
        }

        .mur-accounts-widget__sync-state--error {
            color: #b91c1c;
            background: #fee2e2;
        }

        .dark .mur-accounts-widget__sync-state--error {
            color: #fca5a5;
            background: rgba(248, 113, 113, 0.18);
        }

        .mur-accounts-widget__sync-button {
            position: relative;
            display: inline-grid;
            width: 22px;
            height: 22px;
            place-items: center;
            border: 0;
            border-radius: 999px;
            color: #4d7c3f;
            background: #dcfce7;
            cursor: pointer;
        }

        .dark .mur-accounts-widget__sync-button {
            color: #86efac;
            background: rgba(34, 197, 94, 0.2);
        }

        .mur-accounts-widget__sync-button svg {
            width: 13px;
            height: 13px;
        }

        .mur-accounts-widget__sync-button:disabled {
            cursor: wait;
            opacity: 0.6;
        }

        .mur-accounts-widget__balance {
            text-align: right;
            white-space: nowrap;
        }

        .mur-accounts-widget__amount {
            font-size: 17px;
            font-weight: 700;
            letter-spacing: -0.025em;
            font-variant-numeric: tabular-nums;
            color: var(--mur-text, #1c1917);
        }

        .mur-accounts-widget__limit {
            margin-top: 5px;
            font-size: 11px;
            line-height: 1.35;
            font-variant-numeric: tabular-nums;
            color: var(--mur-muted, #78716c);
        }
    </style>

    <div class="mur-accounts-widget">
        <div class="mur-accounts-widget__header">
            <div>
                <h3 class="mur-accounts-widget__title">{{ __('budget.accounts.plural') }}</h3>
                <p class="mur-accounts-widget__subtitle">{{ __('budget.dashboard.accounts_balances_subtitle') }}</p>
            </div>

            <div class="mur-accounts-widget__count">
                {{ trans_choice('budget.accounts.count', $accounts->count(), ['count' => $accounts->count()]) }}
            </div>
        </div>

        @if ($accounts->isEmpty())
            <div class="mur-accounts-widget__empty">{{ __('budget.dashboard.accounts_empty') }}</div>
        @else
            <div class="mur-accounts-widget__grid">
                @foreach ($accounts as $account)
                    @php
                        $typeIcon = match ($account->type) {
                            'card' => 'heroicon-o-credit-card',
                            'bank' => 'heroicon-o-building-library',
                            'savings' => 'heroicon-o-banknotes',
                            default => 'heroicon-o-wallet',
                        };
                        $accountTransactionsUrl = \App\Filament\Resources\Transactions\TransactionResource::getUrl('index', [
                            'tableFilters' => [
                                'account_id' => ['value' => $account->getKey()],
                            ],
                        ]);
                    @endphp
                    <div class="mur-accounts-widget__card">
                        <div class="mur-accounts-widget__row">
                            <div class="mur-accounts-widget__identity">
                                <span class="mur-accounts-widget__type-icon">
                                    <x-filament::icon :icon="$typeIcon" />
                                </span>

                                <div style="min-width: 0; flex: 1 1 auto">
                                    <a href="{{ $accountTransactionsUrl }}" class="mur-accounts-widget__name">
                                        {{ $account->name }}
                                    </a>

                                    <div class="mur-accounts-widget__badges">
                                        <span class="mur-accounts-widget__badge">
                                            {{ __("budget.account_types.{$account->type}") }}
                                        </span>

                                        <span class="mur-accounts-widget__badge">{{ $account->currency }}</span>

                                        @if ($account->family_id !== null)
                                            <span class="mur-accounts-widget__badge mur-accounts-widget__badge--family">
                                                {{ (int) $account->user_id !== (int) auth()->id()
                                                    ? __('budget.family.shared_by', ['owner' => $account->user?->name ?? ''])
                                                    : __('budget.family.shared_badge') }}
                                            </span>
                                        @endif

                                        @if ($account->is_archived)
                                            <span class="mur-accounts-widget__badge">
                                                {{ __('budget.accounts.archived') }}
                                            </span>
                                        @endif
                                    </div>

                                    @if ($account->sync_source === 'monobank')
                                        <div class="mur-accounts-widget__sync-status">
                                            @if ($account->last_synced_at)
                                                <span class="mur-accounts-widget__sync-state">
                                                    <span>{{ __('budget.accounts.last_synced_at', ['time' => $account->last_synced_at->copy()->timezone(\Filament\Support\Facades\FilamentTimezone::get())->format('d.m.Y H:i')]) }}</span>
                                                    @if ((int) $account->user_id === (int) auth()->id())
                                                        <button
                                                            type="button"
                                                            class="mur-accounts-widget__sync-button"
                                                            aria-label="{{ __('budget.accounts.sync_action') }}"
                                                            data-tooltip="{{ __('budget.accounts.sync_action') }}"
                                                            wire:click="syncMonobankAccount({{ $account->getKey() }})"
                                                            wire:loading.attr="disabled"
                                                            wire:target="syncMonobankAccount({{ $account->getKey() }})"
                                                        >
                                                            <x-filament::icon icon="heroicon-m-arrow-path" />
                                                        </button>
                                                    @endif
                                                </span>
                                            @endif

                                            @if ($account->sync_failed_at)
                                                <span class="mur-accounts-widget__sync-state mur-accounts-widget__sync-state--error">
                                                    {{ __('budget.accounts.sync_api_unavailable') }}
                                                </span>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            </div>

                            <div class="mur-accounts-widget__balance">
                                <div class="mur-accounts-widget__amount">
                                    {{ \App\Support\MoneyFormatter::format($account->balance, $account->currency) }}
                                </div>

                                @if ((float) $account->credit_limit > 0)
                                    <div class="mur-accounts-widget__limit">
                                        {{ __('budget.accounts.credit_limit_amount', ['amount' => \App\Support\MoneyFormatter::format($account->credit_limit, $account->currency)]) }}
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</x-filament-widgets::widget>

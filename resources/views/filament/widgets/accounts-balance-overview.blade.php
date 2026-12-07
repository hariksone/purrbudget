<x-filament-widgets::widget>
    <style>
        .mur-accounts-widget {
            border: 1px solid var(--mur-border, rgba(28, 25, 23, 0.08));
            border-radius: var(--mur-radius, 20px);
            padding: 16px 18px;
            background: var(--mur-surface, #ffffff);
            box-shadow: var(--mur-shadow, 0 1px 2px rgba(0, 0, 0, 0.03));
        }

        .mur-accounts-widget__header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .mur-accounts-widget__title {
            margin: 0;
            font-size: 15px;
            font-weight: 700;
            letter-spacing: -0.02em;
            line-height: 1.25;
            color: var(--mur-text, #1c1917);
        }

        .mur-accounts-widget__subtitle {
            margin: 2px 0 0;
            font-size: 12.5px;
            line-height: 1.35;
            color: var(--mur-muted, #78716c);
        }

        .mur-accounts-widget__count {
            display: inline-flex;
            align-items: center;
            flex-shrink: 0;
            border: 1px solid var(--mur-border, rgba(28, 25, 23, 0.08));
            border-radius: 999px;
            padding: 3px 10px;
            font-size: 11.5px;
            font-weight: 600;
            color: var(--mur-muted, #57534e);
            background: var(--mur-surface-soft, #fafaf7);
        }

        .mur-accounts-widget__empty {
            margin-top: 12px;
            border: 1px dashed var(--mur-border, rgba(28, 25, 23, 0.16));
            border-radius: 14px;
            padding: 18px 16px;
            font-size: 13.5px;
            color: var(--mur-muted, #78716c);
            background: var(--mur-surface-soft, #fafaf7);
        }

        .mur-accounts-widget__grid {
            margin-top: 12px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 10px;
        }

        .mur-accounts-widget__card {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 9px;
            border: 1px solid var(--mur-border, rgba(28, 25, 23, 0.08));
            border-radius: 14px;
            padding: 12px 14px;
            background: var(--mur-surface-soft, #fafaf7);
            transition: border-color 140ms ease, transform 140ms ease, background-color 140ms ease;
        }

        .mur-accounts-widget__card:hover {
            border-color: var(--mur-border-strong, rgba(77, 124, 63, 0.4));
            background: var(--mur-surface-hover, #f2f5ee);
            transform: translateY(-1px);
        }

        .mur-accounts-widget__top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .mur-accounts-widget__identity {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
            flex: 1 1 auto;
        }

        .mur-accounts-widget__type-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 32px;
            height: 32px;
            flex-shrink: 0;
            border-radius: 10px;
            color: var(--mur-brand, #4d7c3f);
            background: var(--mur-brand-soft, rgba(77, 124, 63, 0.12));
        }

        .mur-accounts-widget__type-icon svg {
            width: 16px;
            height: 16px;
        }

        .mur-accounts-widget__name-wrap {
            min-width: 0;
            flex: 1 1 auto;
        }

        .mur-accounts-widget__name {
            display: block;
            margin: 0;
            font-size: 13.5px;
            font-weight: 700;
            line-height: 1.25;
            color: var(--mur-text, #1c1917);
            text-decoration: none;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .mur-accounts-widget__name:hover {
            color: var(--mur-brand, #4d7c3f);
        }

        .mur-accounts-widget__meta {
            margin-top: 2px;
            font-size: 11.5px;
            line-height: 1.25;
            color: var(--mur-muted, #78716c);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .mur-accounts-widget__amount {
            flex-shrink: 0;
            text-align: right;
            white-space: nowrap;
            font-size: 16px;
            font-weight: 700;
            line-height: 1.25;
            letter-spacing: -0.025em;
            font-variant-numeric: tabular-nums;
            color: var(--mur-text, #1c1917);
        }

        .mur-accounts-widget__footer {
            display: flex;
            flex-direction: column;
            gap: 6px;
            padding-top: 8px;
            border-top: 1px solid var(--mur-border, rgba(28, 25, 23, 0.07));
        }

        .mur-accounts-widget__details {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 5px 8px;
        }

        .mur-accounts-widget__badges {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 5px;
            min-width: 0;
        }

        .mur-accounts-widget__badge {
            display: inline-flex;
            align-items: center;
            max-width: 100%;
            border-radius: 999px;
            padding: 2px 8px;
            font-size: 11px;
            font-weight: 600;
            line-height: 1.3;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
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

        .mur-accounts-widget__limit {
            font-size: 11px;
            line-height: 1.3;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
            color: var(--mur-muted, #78716c);
        }

        .mur-accounts-widget__sync-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 6px 8px;
        }

        .mur-accounts-widget__sync-text {
            font-size: 11px;
            line-height: 1.3;
            font-variant-numeric: tabular-nums;
            color: var(--mur-muted, #78716c);
        }

        .mur-accounts-widget__sync-error {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            padding: 2px 8px;
            font-size: 11px;
            font-weight: 600;
            line-height: 1.3;
            color: #b91c1c;
            background: #fee2e2;
        }

        .dark .mur-accounts-widget__sync-error {
            color: #fca5a5;
            background: rgba(248, 113, 113, 0.18);
        }

        .mur-accounts-widget__sync-button {
            display: inline-grid;
            width: 22px;
            height: 22px;
            flex-shrink: 0;
            place-items: center;
            border: 0;
            border-radius: 999px;
            color: #4d7c3f;
            background: #dcfce7;
            cursor: pointer;
            transition: opacity 140ms ease, transform 140ms ease;
        }

        .dark .mur-accounts-widget__sync-button {
            color: #86efac;
            background: rgba(34, 197, 94, 0.2);
        }

        .mur-accounts-widget__sync-button:hover {
            transform: scale(1.06);
        }

        .mur-accounts-widget__sync-button svg {
            width: 12px;
            height: 12px;
        }

        .mur-accounts-widget__sync-button:disabled {
            cursor: wait;
            opacity: 0.6;
        }

        .mur-accounts-widget__sync-button.is-syncing svg {
            animation: mur-accounts-spin 0.9s linear infinite;
        }

        @keyframes mur-accounts-spin {
            to {
                transform: rotate(360deg);
            }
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
                        $hasCreditLimit = (float) $account->credit_limit > 0;
                        $hasFamilyOrArchived = $account->family_id !== null || $account->is_archived;
                        $hasDetailsRow = $hasFamilyOrArchived || $hasCreditLimit;
                        $hasSyncRow = $account->sync_source === 'monobank' && ($account->last_synced_at !== null || $account->sync_failed_at !== null);
                    @endphp
                    <div class="mur-accounts-widget__card">
                        <div class="mur-accounts-widget__top">
                            <div class="mur-accounts-widget__identity">
                                <span class="mur-accounts-widget__type-icon">
                                    <x-filament::icon :icon="$typeIcon" />
                                </span>

                                <div class="mur-accounts-widget__name-wrap">
                                    <a href="{{ $accountTransactionsUrl }}" class="mur-accounts-widget__name" title="{{ $account->name }}">
                                        {{ $account->name }}
                                    </a>

                                    <div class="mur-accounts-widget__meta">
                                        {{ __("budget.account_types.{$account->type}") }} · {{ $account->currency }}
                                    </div>
                                </div>
                            </div>

                            <div class="mur-accounts-widget__amount">
                                {{ \App\Support\MoneyFormatter::format($account->balance, $account->currency) }}
                            </div>
                        </div>

                        @if ($hasDetailsRow || $hasSyncRow)
                            <div class="mur-accounts-widget__footer">
                                @if ($hasDetailsRow)
                                    <div class="mur-accounts-widget__details">
                                        @if ($hasFamilyOrArchived)
                                            <div class="mur-accounts-widget__badges">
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
                                        @endif

                                        @if ($hasCreditLimit)
                                            <div class="mur-accounts-widget__limit">
                                                {{ __('budget.accounts.credit_limit_amount', ['amount' => \App\Support\MoneyFormatter::format($account->credit_limit, $account->currency)]) }}
                                            </div>
                                        @endif
                                    </div>
                                @endif

                                @if ($hasSyncRow)
                                    <div class="mur-accounts-widget__sync-row">
                                        @if ($account->last_synced_at)
                                            <span class="mur-accounts-widget__sync-text">
                                                {{ __('budget.accounts.last_synced_at', ['time' => $account->last_synced_at->copy()->timezone(\Filament\Support\Facades\FilamentTimezone::get())->format('d.m.Y H:i')]) }}
                                            </span>
                                        @endif

                                        @if ($account->sync_failed_at)
                                            <span class="mur-accounts-widget__sync-error">
                                                {{ __('budget.accounts.sync_api_unavailable') }}
                                            </span>
                                        @endif

                                        @if ($account->last_synced_at && (int) $account->user_id === (int) auth()->id())
                                            <button
                                                type="button"
                                                class="mur-accounts-widget__sync-button"
                                                aria-label="{{ __('budget.accounts.sync_action') }}"
                                                title="{{ __('budget.accounts.sync_action') }}"
                                                wire:click="syncMonobankAccount({{ $account->getKey() }})"
                                                wire:loading.attr="disabled"
                                                wire:loading.class="is-syncing"
                                                wire:target="syncMonobankAccount({{ $account->getKey() }})"
                                            >
                                                <x-filament::icon icon="heroicon-m-arrow-path" />
                                            </button>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</x-filament-widgets::widget>

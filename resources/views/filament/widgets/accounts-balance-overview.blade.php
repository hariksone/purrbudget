<x-filament-widgets::widget>
    <style>
        .mur-accounts-widget {
            border: 1px solid rgba(231, 229, 228, 0.9);
            border-radius: 28px;
            padding: 20px;
            background:
                radial-gradient(circle at top right, rgb(36 251 54 / 0.14), transparent 32%),
                linear-gradient(180deg, rgba(255, 255, 255, 0.98), rgba(250, 250, 249, 0.96));
            box-shadow:
                0 1px 2px rgba(0, 0, 0, 0.03),
                0 18px 38px -28px rgb(15 120 39 / 0.22);
        }

        .dark .mur-accounts-widget {
            border-color: rgba(255, 255, 255, 0.08);
            background:
                radial-gradient(circle at top right, rgb(36 251 54 / 0.12), transparent 34%),
                linear-gradient(180deg, rgba(28, 25, 23, 0.96), rgba(17, 24, 39, 0.96));
            box-shadow:
                0 1px 2px rgba(0, 0, 0, 0.28),
                0 20px 44px -28px rgba(0, 0, 0, 0.55);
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
            color: #1c1917;
        }

        .dark .mur-accounts-widget__title {
            color: #fafaf9;
        }

        .mur-accounts-widget__subtitle {
            margin: 4px 0 0;
            font-size: 13px;
            line-height: 1.45;
            color: #78716c;
        }

        .dark .mur-accounts-widget__subtitle {
            color: #a8a29e;
        }

        .mur-accounts-widget__count {
            display: inline-flex;
            align-items: center;
            border: 1px solid rgba(231, 229, 228, 0.9);
            border-radius: 999px;
            padding: 6px 12px;
            font-size: 12px;
            font-weight: 600;
            color: #57534e;
            background: rgba(255, 255, 255, 0.78);
        }

        .dark .mur-accounts-widget__count {
            border-color: rgba(255, 255, 255, 0.08);
            color: #d6d3d1;
            background: rgba(255, 255, 255, 0.04);
        }

        .mur-accounts-widget__empty {
            margin-top: 16px;
            border: 1px dashed rgba(214, 211, 209, 0.95);
            border-radius: 22px;
            padding: 24px 18px;
            font-size: 14px;
            color: #78716c;
            background: rgba(255, 255, 255, 0.72);
        }

        .dark .mur-accounts-widget__empty {
            border-color: rgba(255, 255, 255, 0.1);
            color: #a8a29e;
            background: rgba(255, 255, 255, 0.04);
        }

        .mur-accounts-widget__grid {
            margin-top: 16px;
            display: grid;
            grid-template-columns: repeat(1, minmax(0, 1fr));
            gap: 12px;
        }

        .mur-accounts-widget__card {
            border: 1px solid rgba(231, 229, 228, 0.88);
            border-radius: 22px;
            padding: 16px;
            background: rgba(255, 255, 255, 0.9);
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.03);
            transition:
                border-color 140ms ease,
                transform 140ms ease,
                box-shadow 140ms ease;
        }

        .mur-accounts-widget__card:hover {
            border-color: rgb(33 142 9 / 0.65);
            transform: translateY(-1px);
            box-shadow: 0 12px 24px -20px rgb(15 120 61 / 0.28);
        }

        .dark .mur-accounts-widget__card {
            border-color: rgba(255, 255, 255, 0.08);
            background: rgba(255, 255, 255, 0.05);
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.2);
        }

        .dark .mur-accounts-widget__card:hover {
            border-color: rgb(36 251 40 / 0.34);
            box-shadow: 0 14px 28px -22px rgba(0, 0, 0, 0.55);
        }

        .mur-accounts-widget__row {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
        }

        .mur-accounts-widget__name {
            margin: 0;
            font-size: 14px;
            font-weight: 700;
            color: #1c1917;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .dark .mur-accounts-widget__name {
            color: #fafaf9;
        }

        .mur-accounts-widget__badges {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 10px;
        }

        .mur-accounts-widget__badge {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            padding: 6px 10px;
            font-size: 11px;
            line-height: 1;
            color: #57534e;
            background: #f5f5f4;
        }

        .dark .mur-accounts-widget__badge {
            color: #d6d3d1;
            background: rgba(255, 255, 255, 0.08);
        }

        .mur-accounts-widget__badge--mono {
            position: relative;
            color: rgb(33 142 9 / 0.65);
            background: #d5fec7;
            cursor: pointer;
        }

        .mur-accounts-widget__badge--mono::after {
            position: absolute;
            inset-inline-start: 50%;
            bottom: calc(100% + 8px);
            z-index: 10;
            width: max-content;
            max-width: 220px;
            padding: 7px 9px;
            border-radius: 8px;
            color: #fff;
            background: #292524;
            box-shadow: 0 8px 18px rgb(0 0 0 / 0.16);
            content: attr(data-tooltip);
            font-size: 11px;
            font-weight: 600;
            line-height: 1.3;
            opacity: 0;
            pointer-events: none;
            transform: translateX(-50%);
            visibility: hidden;
        }

        .mur-accounts-widget__badge--mono:hover::after,
        .mur-accounts-widget__badge--mono:focus::after {
            opacity: 1;
            visibility: visible;
        }

        .dark .mur-accounts-widget__badge--mono {
            color: rgb(33 142 9 / 0.65);
            background: rgb(36 251 47 / 0.14);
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
            font-size: 10px;
            font-weight: 600;
            line-height: 1.35;
            color: #78716c;
            background: #f5f5f4;
        }

        .mur-accounts-widget__sync-state--error {
            color: #b91c1c;
            background: #fee2e2;
        }

        .mur-accounts-widget__sync-button {
            position: relative;
            display: inline-grid;
            width: 24px;
            height: 24px;
            place-items: center;
            border: 0;
            border-radius: 999px;
            color: #4d7c3f;
            background: #dcfce7;
            cursor: pointer;
        }

        .mur-accounts-widget__sync-button:hover,
        .mur-accounts-widget__sync-button:focus-visible {
            color: #166534;
            background: #bbf7d0;
            outline: none;
        }

        .mur-accounts-widget__sync-button::after {
            position: absolute;
            inset-inline-start: 50%;
            bottom: calc(100% + 8px);
            z-index: 10;
            width: max-content;
            max-width: 220px;
            padding: 7px 9px;
            border-radius: 8px;
            color: #fff;
            background: #292524;
            box-shadow: 0 8px 18px rgb(0 0 0 / 0.16);
            content: attr(data-tooltip);
            font-size: 11px;
            font-weight: 600;
            line-height: 1.3;
            opacity: 0;
            pointer-events: none;
            transform: translateX(-50%);
            visibility: hidden;
        }

        .mur-accounts-widget__sync-button:hover::after,
        .mur-accounts-widget__sync-button:focus-visible::after {
            opacity: 1;
            visibility: visible;
        }

        .mur-accounts-widget__sync-button svg {
            width: 14px;
            height: 14px;
        }

        .mur-accounts-widget__sync-button:disabled {
            cursor: wait;
            opacity: 0.6;
        }

        .dark .mur-accounts-widget__sync-state {
            color: #d6d3d1;
            background: rgba(255, 255, 255, 0.08);
        }

        .dark .mur-accounts-widget__sync-state--error {
            color: #fca5a5;
            background: rgb(248 113 113 / 0.16);
        }

        .dark .mur-accounts-widget__sync-button {
            color: #86efac;
            background: rgb(34 197 94 / 0.16);
        }

        .mur-accounts-widget__balance {
            text-align: right;
            white-space: nowrap;
        }

        .mur-accounts-widget__amount {
            font-size: 18px;
            font-weight: 700;
            letter-spacing: -0.03em;
            color: #1c1917;
        }

        .dark .mur-accounts-widget__amount {
            color: #fafaf9;
        }

        .mur-accounts-widget__limit {
            margin-top: 6px;
            font-size: 11px;
            line-height: 1.35;
            color: #78716c;
        }

        .dark .mur-accounts-widget__limit {
            color: #a8a29e;
        }

        @media (min-width: 768px) {
            .mur-accounts-widget__grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (min-width: 1280px) {
            .mur-accounts-widget__grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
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
                    <div class="mur-accounts-widget__card">
                        <div class="mur-accounts-widget__row">
                            <div style="min-width: 0; flex: 1 1 auto">
                                <p class="mur-accounts-widget__name">{{ $account->name }}</p>

                                <div class="mur-accounts-widget__badges">
                                    <span class="mur-accounts-widget__badge">
                                        {{ __("budget.account_types.{$account->type}") }}
                                    </span>

                                    <span class="mur-accounts-widget__badge"> {{ $account->currency }} </span>

                                    @if ($account->family_id !== null)
                                        <span class="mur-accounts-widget__badge">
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
                                                <span>{{ __('budget.accounts.last_synced_at', ['time' => $account->last_synced_at->format('d.m.Y H:i')]) }}</span>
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

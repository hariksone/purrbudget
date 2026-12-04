<x-filament-widgets::widget>
    <style>
        .mur-goals-widget {
            border: 1px solid var(--mur-border, rgba(28, 25, 23, 0.08));
            border-radius: var(--mur-radius, 20px);
            padding: 20px;
            background: var(--mur-surface, #ffffff);
            box-shadow: var(--mur-shadow, 0 1px 2px rgba(0, 0, 0, 0.03));
        }

        .mur-goals-widget__title {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: -0.02em;
            color: var(--mur-text, #1c1917);
        }

        .mur-goals-widget__subtitle {
            margin: 4px 0 0;
            font-size: 13px;
            color: var(--mur-muted, #78716c);
        }

        .mur-goals-widget__grid {
            margin-top: 16px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 12px;
        }

        .mur-goals-widget__card {
            border: 1px solid var(--mur-border, rgba(28, 25, 23, 0.08));
            border-radius: 16px;
            padding: 16px;
            background: var(--mur-surface-soft, #fafaf7);
        }

        .mur-goals-widget__top {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 10px;
        }

        .mur-goals-widget__name {
            margin: 0;
            font-size: 14px;
            font-weight: 700;
            color: var(--mur-text, #1c1917);
        }

        .mur-goals-widget__badges {
            margin-top: 6px;
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
        }

        .mur-goals-widget__badge {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            padding: 3px 8px;
            font-size: 11px;
            font-weight: 600;
            color: var(--mur-muted, #57534e);
            background: rgba(120, 113, 108, 0.14);
        }

        .mur-goals-widget__badge--jar {
            color: #166534;
            background: #dcfce7;
        }

        .dark .mur-goals-widget__badge--jar {
            color: #86efac;
            background: rgba(34, 197, 94, 0.18);
        }

        .mur-goals-widget__percent {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            color: #166534;
        }

        .dark .mur-goals-widget__percent {
            color: #86efac;
        }

        .mur-goals-widget__bar {
            margin-top: 12px;
            height: 8px;
            width: 100%;
            overflow: hidden;
            border-radius: 999px;
            background: rgba(120, 113, 108, 0.18);
        }

        .mur-goals-widget__fill {
            height: 100%;
            border-radius: 999px;
            background: #4d7c3f;
        }

        .mur-goals-widget__meta {
            margin-top: 10px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            font-size: 12px;
            font-variant-numeric: tabular-nums;
            color: var(--mur-muted, #57534e);
        }

        .mur-goals-widget__sync {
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

        .dark .mur-goals-widget__sync {
            color: #86efac;
            background: rgba(34, 197, 94, 0.2);
        }

        .mur-goals-widget__sync svg {
            width: 14px;
            height: 14px;
        }
    </style>

    <div class="mur-goals-widget">
        <h3 class="mur-goals-widget__title">{{ __('budget.savings_goals.plural') }}</h3>
        <p class="mur-goals-widget__subtitle">{{ __('budget.savings_goals.widget_subtitle') }}</p>

        @if ($goals->isEmpty())
            <p class="mur-goals-widget__subtitle" style="margin-top: 12px">{{ __('budget.savings_goals.widget_empty') }}</p>
        @else
            <div class="mur-goals-widget__grid">
                @foreach ($goals as $goal)
                    @php($percentage = $goal->progressPercentage())
                    @php($barWidth = min(100, max(0, $percentage)))
                    <div class="mur-goals-widget__card">
                        <div class="mur-goals-widget__top">
                            <div>
                                <p class="mur-goals-widget__name">{{ $goal->name }}</p>
                                <div class="mur-goals-widget__badges">
                                    @if ($goal->external_source === 'monobank_jar')
                                        <span class="mur-goals-widget__badge mur-goals-widget__badge--jar">
                                            {{ __('budget.savings_goals.monobank_jar_badge') }}
                                        </span>
                                    @elseif ($goal->account)
                                        <span class="mur-goals-widget__badge">{{ $goal->account->name }}</span>
                                    @endif

                                    @if ($goal->family_id !== null)
                                        <span class="mur-goals-widget__badge">
                                            {{ (int) $goal->user_id !== (int) auth()->id()
                                                ? __('budget.family.shared_by', ['owner' => $goal->user?->name ?? ''])
                                                : __('budget.family.shared_badge') }}
                                        </span>
                                    @endif

                                    @if ($goal->target_date)
                                        <span class="mur-goals-widget__badge">
                                            {{ __('budget.savings_goals.target_date_short', ['date' => $goal->target_date->format('d.m.Y')]) }}
                                        </span>
                                    @endif
                                </div>
                            </div>

                            <div class="mur-goals-widget__percent">
                                <span>{{ number_format($percentage, 0) }}%</span>
                                @if ($goal->external_source === 'monobank_jar' && (int) $goal->user_id === (int) auth()->id())
                                    <button
                                        type="button"
                                        class="mur-goals-widget__sync"
                                        aria-label="{{ __('budget.savings_goals.sync_jar_action') }}"
                                        wire:click="syncMonobankJar({{ $goal->getKey() }})"
                                        wire:loading.attr="disabled"
                                        wire:target="syncMonobankJar({{ $goal->getKey() }})"
                                    >
                                        <x-filament::icon icon="heroicon-m-arrow-path" />
                                    </button>
                                @endif
                            </div>
                        </div>

                        <div class="mur-goals-widget__bar">
                            <div class="mur-goals-widget__fill" style="width: {{ $barWidth }}%"></div>
                        </div>

                        <div class="mur-goals-widget__meta">
                            <span>
                                {{ \App\Support\MoneyFormatter::format($goal->effectiveCurrentAmount(), $goal->effectiveCurrency()) }}
                                /
                                {{ \App\Support\MoneyFormatter::format($goal->target_amount, $goal->effectiveCurrency()) }}
                            </span>
                            <span>
                                {{ __('budget.savings_goals.left_to_save', ['amount' => \App\Support\MoneyFormatter::format($goal->remainingAmount(), $goal->effectiveCurrency())]) }}
                            </span>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</x-filament-widgets::widget>

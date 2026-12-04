<x-filament-widgets::widget>
    <style>
        .mur-recurring-widget {
            border: 1px solid var(--mur-border, rgba(28, 25, 23, 0.08));
            border-radius: var(--mur-radius, 20px);
            padding: 20px;
            background: var(--mur-surface, #ffffff);
            box-shadow: var(--mur-shadow, 0 1px 2px rgba(0, 0, 0, 0.03));
        }

        .mur-recurring-widget__title {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: -0.02em;
            color: var(--mur-text, #1c1917);
        }

        .mur-recurring-widget__subtitle {
            margin: 4px 0 0;
            font-size: 13px;
            color: var(--mur-muted, #78716c);
        }

        .mur-recurring-widget__list {
            margin-top: 16px;
            display: grid;
            grid-template-columns: repeat(1, minmax(0, 1fr));
            gap: 10px;
        }

        .mur-recurring-widget__item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            border: 1px solid var(--mur-border, rgba(28, 25, 23, 0.08));
            border-radius: 16px;
            padding: 14px 16px;
            background: var(--mur-surface-soft, #fafaf7);
        }

        .mur-recurring-widget__name {
            margin: 0;
            font-size: 14px;
            font-weight: 700;
            color: var(--mur-text, #1c1917);
        }

        .mur-recurring-widget__meta {
            margin-top: 4px;
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            font-size: 12px;
            color: var(--mur-muted, #78716c);
        }

        .mur-recurring-widget__badge {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            padding: 2px 8px;
            font-size: 11px;
            font-weight: 600;
            color: var(--mur-muted, #57534e);
            background: rgba(120, 113, 108, 0.14);
        }

        .mur-recurring-widget__badge--due {
            color: #b91c1c;
            background: #fee2e2;
        }

        .dark .mur-recurring-widget__badge--due {
            color: #fca5a5;
            background: rgba(239, 68, 68, 0.2);
        }

        .mur-recurring-widget__badge--soon {
            color: #92400e;
            background: #fef3c7;
        }

        .dark .mur-recurring-widget__badge--soon {
            color: #fcd34d;
            background: rgba(245, 158, 11, 0.2);
        }

        .mur-recurring-widget__right {
            display: flex;
            align-items: center;
            gap: 12px;
            white-space: nowrap;
        }

        .mur-recurring-widget__amount {
            font-size: 15px;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            color: var(--mur-text, #1c1917);
        }

        .mur-recurring-widget__button {
            border: 0;
            border-radius: 999px;
            padding: 6px 12px;
            font-size: 12px;
            font-weight: 600;
            color: #fff;
            background: #4d7c3f;
            cursor: pointer;
        }

        .mur-recurring-widget__button:hover {
            background: #3f6633;
        }

        @media (min-width: 1024px) {
            .mur-recurring-widget__list {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
    </style>

    <div class="mur-recurring-widget">
        <h3 class="mur-recurring-widget__title">{{ __('budget.recurring.upcoming_title') }}</h3>
        <p class="mur-recurring-widget__subtitle">{{ __('budget.recurring.upcoming_subtitle') }}</p>

        @if ($items->isEmpty())
            <p class="mur-recurring-widget__subtitle" style="margin-top: 12px">{{ __('budget.recurring.upcoming_empty') }}</p>
        @else
            <div class="mur-recurring-widget__list">
                @foreach ($items as $item)
                    @php($isOverdue = $item->next_run_at->isPast() && ! $item->next_run_at->isToday())
                    @php($isSoon = ! $isOverdue && $item->next_run_at->diffInDays(now()->startOfDay(), false) >= -3)
                    <div class="mur-recurring-widget__item">
                        <div style="min-width: 0">
                            <p class="mur-recurring-widget__name">{{ $item->name }}</p>
                            <div class="mur-recurring-widget__meta">
                                <span @class([
                                    'mur-recurring-widget__badge',
                                    'mur-recurring-widget__badge--due' => $isOverdue,
                                    'mur-recurring-widget__badge--soon' => $isSoon,
                                ])>
                                    {{ $item->next_run_at->format('d.m.Y') }}
                                </span>
                                @if ($item->account)
                                    <span>{{ $item->account->name }}</span>
                                @endif
                                @if ($item->category)
                                    <span>· {{ $item->category->display_name }}</span>
                                @endif
                            </div>
                        </div>

                        <div class="mur-recurring-widget__right">
                            <span class="mur-recurring-widget__amount">
                                {{ \App\Support\MoneyFormatter::format($item->amount, $item->account?->currency) }}
                            </span>
                            <button
                                type="button"
                                class="mur-recurring-widget__button"
                                wire:click="recordRecurring({{ $item->getKey() }})"
                                wire:loading.attr="disabled"
                                wire:target="recordRecurring({{ $item->getKey() }})"
                            >
                                {{ __('budget.recurring.record_short') }}
                            </button>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</x-filament-widgets::widget>

<x-filament-widgets::widget>
    <style>
        .mur-budgets-widget {
            border: 1px solid rgba(231, 229, 228, 0.9);
            border-radius: 28px;
            padding: 20px;
            background: linear-gradient(180deg, rgba(255, 255, 255, 0.98), rgba(250, 250, 249, 0.96));
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.03);
        }

        .mur-budgets-widget__header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 16px;
        }

        .mur-budgets-widget__title {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: -0.02em;
            color: #1c1917;
        }

        .mur-budgets-widget__subtitle {
            margin: 4px 0 0;
            font-size: 13px;
            color: #78716c;
        }

        .mur-budgets-widget__grid {
            margin-top: 16px;
            display: grid;
            grid-template-columns: repeat(1, minmax(0, 1fr));
            gap: 12px;
        }

        .mur-budgets-widget__card {
            border: 1px solid rgba(231, 229, 228, 0.88);
            border-radius: 20px;
            padding: 16px;
            background: rgba(255, 255, 255, 0.95);
        }

        .mur-budgets-widget__card--warning {
            border-color: rgba(245, 158, 11, 0.55);
        }

        .mur-budgets-widget__card--exceeded {
            border-color: rgba(239, 68, 68, 0.6);
            background: rgba(254, 242, 242, 0.55);
        }

        .mur-budgets-widget__top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .mur-budgets-widget__name {
            margin: 0;
            font-size: 14px;
            font-weight: 700;
            color: #1c1917;
        }

        .mur-budgets-widget__percent {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            padding: 4px 10px;
            font-size: 11px;
            font-weight: 700;
            color: #166534;
            background: #dcfce7;
        }

        .mur-budgets-widget__percent--warning {
            color: #92400e;
            background: #fef3c7;
        }

        .mur-budgets-widget__percent--exceeded {
            color: #991b1b;
            background: #fee2e2;
        }

        .mur-budgets-widget__bar {
            margin-top: 12px;
            height: 8px;
            width: 100%;
            overflow: hidden;
            border-radius: 999px;
            background: #e7e5e4;
        }

        .mur-budgets-widget__fill {
            height: 100%;
            border-radius: 999px;
            background: #4d7c3f;
        }

        .mur-budgets-widget__fill--warning {
            background: #f59e0b;
        }

        .mur-budgets-widget__fill--exceeded {
            background: #dc2626;
        }

        .mur-budgets-widget__meta {
            margin-top: 10px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            font-size: 12px;
            color: #57534e;
        }

        .mur-budgets-widget__remaining--exceeded {
            font-weight: 700;
            color: #b91c1c;
        }

        @media (min-width: 768px) {
            .mur-budgets-widget__grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (min-width: 1280px) {
            .mur-budgets-widget__grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }
    </style>

    <div class="mur-budgets-widget">
        <div class="mur-budgets-widget__header">
            <div>
                <h3 class="mur-budgets-widget__title">{{ __('budget.budgets.plural') }}</h3>
                <p class="mur-budgets-widget__subtitle">{{ __('budget.budgets.widget_subtitle') }}</p>
            </div>
        </div>

        @if ($items->isEmpty())
            <p class="mur-budgets-widget__subtitle" style="margin-top: 12px">{{ __('budget.budgets.widget_empty') }}</p>
        @else
            <div class="mur-budgets-widget__grid">
                @foreach ($items as $item)
                    @php($budget = $item['budget'])
                    @php($status = $item['status'])
                    <div class="mur-budgets-widget__card mur-budgets-widget__card--{{ $status }}">
                        <div class="mur-budgets-widget__top">
                            <p class="mur-budgets-widget__name">{{ $budget->category?->display_name }}</p>
                            <span class="mur-budgets-widget__percent mur-budgets-widget__percent--{{ $status }}">
                                {{ number_format($item['percentage'], 0) }}%
                            </span>
                        </div>

                        <div class="mur-budgets-widget__bar">
                            <div
                                class="mur-budgets-widget__fill mur-budgets-widget__fill--{{ $status }}"
                                style="width: {{ $item['bar_percentage'] }}%"
                            ></div>
                        </div>

                        <div class="mur-budgets-widget__meta">
                            <span>
                                {{ \App\Support\MoneyFormatter::format($item['spent'], $budget->currency) }}
                                /
                                {{ \App\Support\MoneyFormatter::format($item['limit'], $budget->currency) }}
                            </span>

                            @if ($item['remaining'] < 0)
                                <span class="mur-budgets-widget__remaining--exceeded">
                                    {{ __('budget.budgets.exceeded_by', ['amount' => \App\Support\MoneyFormatter::format(abs($item['remaining']), $budget->currency)]) }}
                                </span>
                            @else
                                <span>
                                    {{ __('budget.budgets.remaining_amount', ['amount' => \App\Support\MoneyFormatter::format($item['remaining'], $budget->currency)]) }}
                                </span>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</x-filament-widgets::widget>

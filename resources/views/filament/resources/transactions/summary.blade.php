@php
    /** @var array{
     *     income_primary: string,
     *     income_secondary: ?string,
     *     expense_primary: string,
     *     expense_secondary: ?string,
     *     net_formatted: string,
     *     net_positive: bool,
     *     net_negative: bool,
     *     total_count: int,
     *     transfers_count: int
     * } $summary
     */
    $presets = [
        'this_month' => __('budget.transactions.periods.this_month'),
        'last_month' => __('budget.transactions.periods.last_month'),
        'today' => __('budget.transactions.periods.today'),
        'last_7_days' => __('budget.transactions.periods.last_7_days'),
        'this_year' => __('budget.transactions.periods.this_year'),
        'all' => __('budget.transactions.periods.all'),
    ];
@endphp

<div class="mur-tx-toolbar-stack">
    <div class="mur-period-chips" role="group" aria-label="{{ __('budget.transactions.filter_period') }}">
        @foreach ($presets as $presetKey => $presetLabel)
            <button
                type="button"
                wire:click="applyPeriodPreset('{{ $presetKey }}')"
                @class([
                    'mur-period-chip',
                    'is-active' => ($activePreset ?? null) === $presetKey,
                ])
            >
                {{ $presetLabel }}
            </button>
        @endforeach
    </div>

    <div class="mur-tx-summary" aria-label="Transactions summary">
        <div class="mur-tx-summary__card">
            <span class="mur-tx-summary__label">{{ __('budget.transaction_types.income') }}</span>
            <span class="mur-tx-summary__value mur-tx-summary__value--income mur-tabular mur-sensitive">
                +{{ $summary['income_primary'] }}
            </span>
            @if (filled($summary['income_secondary']))
                <span class="mur-tx-summary__sub mur-tabular mur-sensitive">{{ $summary['income_secondary'] }}</span>
            @endif
        </div>

        <div class="mur-tx-summary__card">
            <span class="mur-tx-summary__label">{{ __('budget.transaction_types.expense') }}</span>
            <span class="mur-tx-summary__value mur-tx-summary__value--expense mur-tabular mur-sensitive">
                -{{ $summary['expense_primary'] }}
            </span>
            @if (filled($summary['expense_secondary']))
                <span class="mur-tx-summary__sub mur-tabular mur-sensitive">{{ $summary['expense_secondary'] }}</span>
            @endif
        </div>

        <div class="mur-tx-summary__card">
            <span class="mur-tx-summary__label">{{ __('budget.dashboard.net_cashflow') }}</span>
            <span @class([
                'mur-tx-summary__value',
                'mur-tabular',
                'mur-sensitive',
                'mur-tx-summary__value--income' => $summary['net_positive'],
                'mur-tx-summary__value--expense' => $summary['net_negative'],
            ])>
                {{ $summary['net_formatted'] }}
            </span>
        </div>

        <div class="mur-tx-summary__card">
            <span class="mur-tx-summary__label">{{ __('budget.transactions.summary_count') }}</span>
            <span class="mur-tx-summary__value mur-tabular">{{ $summary['total_count'] }}</span>
            @if ($summary['transfers_count'] > 0)
                <span class="mur-tx-summary__sub">
                    {{ __('budget.transactions.summary_transfers', ['count' => $summary['transfers_count']]) }}
                </span>
            @endif
        </div>
    </div>
</div>

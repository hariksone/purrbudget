@php
    $presets = [
        'this_month' => __('budget.transactions.periods.this_month'),
        'last_month' => __('budget.transactions.periods.last_month'),
        'last_7_days' => __('budget.transactions.periods.last_7_days'),
        'last_30_days' => __('budget.transactions.periods.last_30_days'),
        'this_year' => __('budget.transactions.periods.this_year'),
    ];
@endphp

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

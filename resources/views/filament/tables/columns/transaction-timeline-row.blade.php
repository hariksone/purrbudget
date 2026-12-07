@php
    /** @var \App\Models\Transaction $record */
    $record = $getRecord();

    $defaultColor = match ($record->type) {
        'income' => '#16A34A',
        'transfer' => '#64748B',
        default => '#E11D48',
    };

    $iconBg = filled($record->category?->color) && $record->type !== 'transfer'
        ? $record->category->color
        : $defaultColor;

    $iconName = match (true) {
        $record->type === 'transfer' => 'heroicon-o-arrows-right-left',
        filled($record->category?->icon) => $record->category->icon,
        $record->type === 'income' => 'heroicon-o-banknotes',
        default => 'heroicon-o-tag',
    };

    $destinationName = $record->transferDestinationAccount?->name ?? __('budget.common.not_specified');
    $categoryLabel = $record->category?->display_name ?? __('budget.categories.without_category');

    $title = match (true) {
        filled($record->note) => $record->note,
        $record->type === 'transfer' => '→ '.$destinationName,
        default => $categoryLabel,
    };

    $timezone = \Filament\Support\Facades\FilamentTimezone::get();

    $metaParts = [
        e($record->happened_at->copy()->timezone($timezone)->format('H:i')),
        e($record->account?->name ?? __('budget.transactions.without_account')),
    ];

    if ($record->type === 'transfer') {
        $destinationMeta = e('→ '.$destinationName);

        if ($record->destination_amount !== null) {
            $formattedDestination = \App\Support\MoneyFormatter::format(
                $record->destination_amount,
                $record->transferDestinationAccount?->currency,
            );
            $destinationMeta .= ' <span class="mur-sensitive">(+'.e($formattedDestination).')</span>';
        }

        $metaParts[] = $destinationMeta;
    } elseif (filled($record->note)) {
        $metaParts[] = e($categoryLabel);
    }

    if ($record->account?->family_id !== null && $record->author !== null) {
        $metaParts[] = e($record->author->name);
    }

    if ($record->exclude_from_analytics && $record->type !== 'transfer') {
        $metaParts[] = e(__('budget.transactions.excluded_badge'));
    }

    $formattedAmount = \App\Support\MoneyFormatter::format($record->amount, $record->account?->currency);
    $signedAmount = match ($record->type) {
        'income' => '+'.$formattedAmount,
        'expense' => '-'.$formattedAmount,
        default => $formattedAmount,
    };

    $amountModifier = match ($record->type) {
        'income' => 'mur-tx-row__amount--income',
        'expense' => 'mur-tx-row__amount--expense',
        default => 'mur-tx-row__amount--transfer',
    };
@endphp

<div class="mur-tx-row {{ $record->exclude_from_analytics ? 'mur-tx-row--excluded' : '' }}">
    <div class="mur-tx-row__left">
        <span class="mur-tx-row__icon" style="background-color: {{ $iconBg }}">
            <x-filament::icon :icon="$iconName" />
        </span>

        <div class="mur-tx-row__body">
            <p class="mur-tx-row__title">{{ $title }}</p>
            <p class="mur-tx-row__meta">{!! implode(' · ', $metaParts) !!}</p>
        </div>
    </div>

    <div class="mur-tx-row__amount {{ $amountModifier }}">
        {{ $signedAmount }}
    </div>
</div>

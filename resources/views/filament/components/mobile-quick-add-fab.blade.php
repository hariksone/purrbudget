@if (auth()->check() && ! request()->routeIs('filament.app.resources.transactions.create'))
    @if (request()->routeIs('filament.app.pages.dashboard', 'filament.app.resources.transactions.index'))
        <button
            type="button"
            onclick="window.Livewire?.dispatch('open-quick-transaction')"
            class="mur-mobile-fab"
            aria-label="{{ __('budget.transactions.add_action') }}"
            title="{{ __('budget.transactions.add_action') }}"
        >
            <x-filament::icon icon="heroicon-m-plus" />
        </button>
    @else
        <a
            href="{{ \App\Filament\Resources\Transactions\TransactionResource::getUrl('create', ['type' => 'expense']) }}"
            class="mur-mobile-fab"
            aria-label="{{ __('budget.transactions.add_action') }}"
            title="{{ __('budget.transactions.add_action') }}"
        >
            <x-filament::icon icon="heroicon-m-plus" />
        </a>
    @endif
@endif

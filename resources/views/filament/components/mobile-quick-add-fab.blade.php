@if (auth()->check() && ! request()->routeIs('filament.app.resources.transactions.create'))
    <a
        href="{{ \App\Filament\Resources\Transactions\TransactionResource::getUrl('create', ['type' => 'expense']) }}"
        class="mur-mobile-fab"
        aria-label="{{ __('budget.transactions.add_expense') }}"
        title="{{ __('budget.transactions.add_expense') }}"
    >
        <x-filament::icon icon="heroicon-m-plus" />
    </a>
@endif

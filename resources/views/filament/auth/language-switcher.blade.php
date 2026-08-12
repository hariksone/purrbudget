@php
    $plugin = app(\Prunacatalin\FilamentLocaleSwitcher\LocaleSwitchPlugin::class);
    $currentLocale = app()->getLocale();
@endphp

<nav aria-label="Language" style="position: fixed; top: 1rem; inset-inline-end: 1rem; z-index: 20">
    <div
        role="group"
        aria-label="Language"
        style="
            display: flex;
            overflow: hidden;
            border: 1px solid var(--gray-300, #d1d5db);
            border-radius: 0.5rem;
            background: white;
            box-shadow: 0 1px 2px rgb(0 0 0 / 0.05);
        "
    >
        @foreach ($plugin->getLocales() as $locale)
            @php($isCurrentLocale = $locale === $currentLocale)

            <form
                method="POST"
                action="{{ route('filament-locale-switcher.switch', ['locale' => $locale]) }}"
                style="margin: 0"
            >
                @csrf

                <button
                    type="submit"
                    style="padding: 0.375rem 0.625rem; border: 0; background: {{ $isCurrentLocale ? '#4d7c3f' : 'white' }}; color: {{ $isCurrentLocale ? 'white' : '#374151' }}; cursor: pointer; font-size: 0.875rem; font-weight: {{ $isCurrentLocale ? '700' : '500' }};"
                >
                    {{ $plugin->getLabel($locale) }}
                </button>
            </form>
        @endforeach
    </div>
</nav>

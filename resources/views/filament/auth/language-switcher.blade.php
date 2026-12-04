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
            align-items: center;
            gap: 4px;
            padding: 4px;
            border: 1px solid var(--mur-border, #d1d5db);
            border-radius: 9999px;
            background: var(--mur-surface, #ffffff);
            box-shadow: var(--mur-shadow, 0 2px 8px rgb(0 0 0 / 0.06));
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
                    style="
                        display: inline-flex;
                        align-items: center;
                        gap: 6px;
                        padding: 0.35rem 0.7rem;
                        border: 0;
                        border-radius: 9999px;
                        background: {{ $isCurrentLocale ? 'var(--mur-brand, #4d7c3f)' : 'transparent' }};
                        color: {{ $isCurrentLocale ? '#ffffff' : 'var(--mur-text, #374151)' }};
                        cursor: pointer;
                        font-size: 0.8125rem;
                        font-weight: {{ $isCurrentLocale ? '600' : '500' }};
                        transition: background-color 150ms ease, color 150ms ease;
                    "
                >
                    @include('filament.components.locale-flag', ['locale' => $locale, 'size' => 16])
                    <span>{{ $plugin->getLabel($locale) }}</span>
                </button>
            </form>
        @endforeach
    </div>
</nav>

@php
    /** @var \Prunacatalin\FilamentLocaleSwitcher\LocaleSwitchPlugin $plugin */
    /** @var string $current */
@endphp

<div
    class="fi-locale-switcher mur-locale-switcher"
    style="inset-inline-end: {{ $plugin->getTopbarOffset() }};"
>
    @include('filament.components.privacy-mode-toggle')

    <div
        x-data="{ open: false }"
        @click.outside="open = false"
        @keydown.escape.window="open = false"
        class="mur-locale-dropdown"
    >
        <button
            type="button"
            @click="open = ! open"
            class="mur-locale-trigger"
            :class="{ 'is-open': open }"
            :aria-expanded="open"
            aria-haspopup="menu"
            aria-label="{{ $plugin->getLabel($current) }}"
            title="{{ $plugin->getLabel($current) }}"
        >
            @include('filament.components.locale-flag', ['locale' => $current, 'size' => 18])

            <span class="mur-locale-code">{{ strtoupper($current) }}</span>

            <svg
                xmlns="http://www.w3.org/2000/svg"
                viewBox="0 0 20 20"
                fill="currentColor"
                class="mur-locale-chevron"
                aria-hidden="true"
            >
                <path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
            </svg>
        </button>

        <div
            x-show="open"
            x-cloak
            x-transition.origin.top.right
            role="menu"
            class="fi-dropdown-panel mur-locale-menu"
        >
            @foreach ($plugin->getLocales() as $code)
                @php($active = $code === $current)

                <form
                    method="POST"
                    action="{{ route('filament-locale-switcher.switch', ['locale' => $code]) }}"
                    class="mur-locale-form"
                >
                    @csrf

                    <button
                        type="submit"
                        class="mur-locale-item {{ $active ? 'is-active' : '' }}"
                        role="menuitem"
                    >
                        @include('filament.components.locale-flag', ['locale' => $code, 'size' => 18])

                        <span class="mur-locale-label">{{ $plugin->getLabel($code) }}</span>

                        @if ($active)
                            <svg
                                xmlns="http://www.w3.org/2000/svg"
                                viewBox="0 0 20 20"
                                fill="currentColor"
                                class="mur-locale-check"
                                aria-hidden="true"
                            >
                                <path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 0 1 .143 1.052l-8 10.5a.75.75 0 0 1-1.127.075l-4.5-4.5a.75.75 0 0 1 1.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 0 1 1.05-.143Z" clip-rule="evenodd" />
                            </svg>
                        @endif
                    </button>
                </form>
            @endforeach
        </div>
    </div>
</div>

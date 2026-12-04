@php
    $flagSize = (int) ($size ?? 20);
@endphp

<span
    class="mur-locale-flag"
    style="width: {{ $flagSize }}px; height: {{ $flagSize }}px;"
    aria-hidden="true"
>
    @if ($locale === 'uk')
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="100%" height="100%">
            <rect width="24" height="12" y="0" fill="#0057B7" />
            <rect width="24" height="12" y="12" fill="#FFD700" />
        </svg>
    @elseif ($locale === 'en')
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="100%" height="100%">
            <rect width="24" height="24" fill="#012169" />
            <path d="M0 0L24 24M24 0L0 24" stroke="#FFFFFF" stroke-width="4.4" />
            <path d="M0 0L24 24M24 0L0 24" stroke="#C8102E" stroke-width="2" />
            <path d="M12 0V24M0 12H24" stroke="#FFFFFF" stroke-width="7.2" />
            <path d="M12 0V24M0 12H24" stroke="#C8102E" stroke-width="4.2" />
        </svg>
    @else
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" width="100%" height="100%">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 21a9.004 9.004 0 0 0 8.716-6.747M12 21a9.004 9.004 0 0 1-8.716-6.747M12 21c2.485 0 4.5-4.03 4.5-9S14.485 3 12 3m0 18c-2.485 0-4.5-4.03-4.5-9S9.515 3 12 3m0 0a8.997 8.997 0 0 1 7.843 4.582M12 3a8.997 8.997 0 0 0-7.843 4.582m15.686 0A11.953 11.953 0 0 1 12 10.5c-2.998 0-5.74-1.1-7.843-2.918m15.686 0A8.959 8.959 0 0 1 21 12c0 .778-.099 1.533-.284 2.253m0 0A17.919 17.919 0 0 1 12 16.5c-3.162 0-6.133-.815-8.716-2.247m0 0A9.015 9.015 0 0 1 3 12c0-1.605.42-3.113 1.157-4.418" />
        </svg>
    @endif
</span>

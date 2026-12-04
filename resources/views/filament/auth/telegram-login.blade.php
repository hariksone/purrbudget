@php
    $botUsername = ltrim(trim((string) config('services.telegram.bot_username')), '@');
@endphp

@if ($botUsername !== '')
    <div style="margin-top: 1.25rem; text-align: center">
        <div
            style="
                display: flex;
                align-items: center;
                gap: 0.75rem;
                margin-bottom: 1rem;
                color: #78716c;
                font-size: 0.8125rem;
            "
        >
            <span style="flex: 1; height: 1px; background: #e7e5e4"></span>
            <span>{{ __('budget.telegram.or_continue_with') }}</span>
            <span style="flex: 1; height: 1px; background: #e7e5e4"></span>
        </div>

        <div style="display: flex; justify-content: center">
            <script
                async
                src="https://telegram.org/js/telegram-widget.js?22"
                data-telegram-login="{{ $botUsername }}"
                data-size="large"
                data-radius="10"
                data-auth-url="{{ route('auth.telegram.callback') }}"
                data-request-access="write"
            ></script>
        </div>
    </div>
@endif

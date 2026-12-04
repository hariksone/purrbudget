@php
    $botUsername = ltrim(trim((string) config('services.telegram.bot_username')), '@');
@endphp

@if ($botUsername !== '')
    <div
        x-data="{
            state: 'idle',
            botUrl: null,
            pollTimer: null,
            async startLogin() {
                this.state = 'starting';
                this.stopPolling();

                try {
                    const response = await fetch(@js(route('auth.telegram.start')), {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': @js(csrf_token()),
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });

                    if (! response.ok) {
                        this.state = 'error';
                        return;
                    }

                    const data = await response.json();
                    this.botUrl = data.url;
                    this.state = 'waiting';

                    window.open(this.botUrl, '_blank', 'noopener,noreferrer');

                    this.pollTimer = setInterval(() => this.pollStatus(), 2000);
                } catch (error) {
                    this.state = 'error';
                }
            },
            async pollStatus() {
                try {
                    const response = await fetch(@js(route('auth.telegram.status')), {
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });

                    if (! response.ok) {
                        return;
                    }

                    const data = await response.json();

                    if (data.status === 'authenticated') {
                        this.stopPolling();
                        window.location.href = data.redirect || '/';
                    } else if (data.status === 'expired') {
                        this.stopPolling();
                        this.state = 'expired';
                    }
                } catch (error) {
                    // Retry on next tick
                }
            },
            stopPolling() {
                if (this.pollTimer) {
                    clearInterval(this.pollTimer);
                    this.pollTimer = null;
                }
            },
        }"
        x-on:beforeunload.window="stopPolling()"
        style="margin-top: 1.25rem; text-align: center"
    >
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

        <button
            type="button"
            x-on:click="startLogin()"
            x-bind:disabled="state === 'starting'"
            style="
                display: inline-flex;
                width: 100%;
                align-items: center;
                justify-content: center;
                gap: 0.5rem;
                border: 0;
                border-radius: 0.625rem;
                padding: 0.625rem 1rem;
                font-size: 0.875rem;
                font-weight: 600;
                color: #ffffff;
                background: #229ed9;
                cursor: pointer;
                box-shadow: 0 1px 2px rgb(0 0 0 / 0.08);
            "
        >
            <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                <path d="M21.944 4.667a1.5 1.5 0 0 0-1.6-.23L2.95 11.49a1.2 1.2 0 0 0 .09 2.25l4.41 1.45 1.7 5.26a1.1 1.1 0 0 0 1.84.42l2.53-2.54 4.54 3.35a1.5 1.5 0 0 0 2.36-.92l2.77-14.6a1.5 1.5 0 0 0-1.246-1.493ZM9.36 14.72l8.98-6.4-7.03 7.77-.37 2.86-1.58-4.23Z" />
            </svg>
            <span x-text="state === 'waiting' ? @js(__('budget.telegram.waiting_bot_confirmation')) : @js(__('budget.telegram.login_via_bot'))"></span>
        </button>

        <template x-if="state === 'waiting' && botUrl">
            <p style="margin-top: 0.75rem; font-size: 0.8125rem; color: #57534e; line-height: 1.4">
                {{ __('budget.telegram.waiting_bot_hint') }}
                <a
                    x-bind:href="botUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    style="color: #229ed9; font-weight: 600; text-decoration: underline"
                >
                    {{ __('budget.telegram.open_bot_again') }}
                </a>
            </p>
        </template>

        <template x-if="state === 'expired'">
            <p style="margin-top: 0.75rem; font-size: 0.8125rem; color: #b91c1c">
                {{ __('budget.telegram.login_link_expired') }}
            </p>
        </template>

        <template x-if="state === 'error'">
            <p style="margin-top: 0.75rem; font-size: 0.8125rem; color: #b91c1c">
                {{ __('budget.telegram.auth_failed_body') }}
            </p>
        </template>
    </div>
@endif

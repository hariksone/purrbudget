@php
    $endpoint = $endpoint ?? url('/mcp/purrbudget');
    $freshToken = $freshToken ?? null;
    $freshTokenName = $freshTokenName ?? null;
    $freshOAuthClientId = $freshOAuthClientId ?? null;
    $freshOAuthClientSecret = $freshOAuthClientSecret ?? null;
    $freshOAuthClientName = $freshOAuthClientName ?? null;
    $tokens = $tokens ?? [];
    $oauthClients = $oauthClients ?? [];
    $configSnippet = $configSnippet ?? '';
@endphp

<div class="mur-mcp">
    {{-- Endpoint URL + OAuth 2.1 note --}}
    <div x-data="{ copied: false }" class="mur-mcp-card">
        <div class="mur-mcp-row">
            <div class="mur-mcp-min0">
                <div class="mur-mcp-label">
                    {{ __('budget.mcp.endpoint_label') }}
                </div>
                <code class="mur-mcp-endpoint">{{ $endpoint }}</code>
            </div>

            <button
                type="button"
                @click="navigator.clipboard?.writeText(@js($endpoint)); copied = true; setTimeout(() => copied = false, 2000)"
                class="mur-mcp-btn"
            >
                <span x-show="!copied">{{ __('budget.mcp.copy') }}</span>
                <span x-show="copied" x-cloak class="mur-mcp-copied">{{ __('budget.mcp.copied') }}</span>
            </button>
        </div>

        <p class="mur-mcp-hint">
            {{ __('budget.mcp.oauth_hint') }}
        </p>
    </div>

    {{-- One-time newly created Bearer token banner --}}
    @if (filled($freshToken))
        <div x-data="{ copied: false }" class="mur-mcp-alert mur-mcp-alert--success">
            <div class="mur-mcp-alert__head">
                <div>
                    <div class="mur-mcp-alert__title">
                        {{ __('budget.mcp.token_created_title') }}@if (filled($freshTokenName)) — {{ $freshTokenName }}@endif
                    </div>
                    <p class="mur-mcp-alert__desc">
                        {{ __('budget.mcp.token_created_warning') }}
                    </p>
                </div>

                <button type="button" wire:click="dismissFreshMcpToken" class="mur-mcp-link">
                    {{ __('budget.mcp.dismiss') }}
                </button>
            </div>

            <div class="mur-mcp-secret-row">
                <code class="mur-mcp-secret-box">{{ $freshToken }}</code>

                <button
                    type="button"
                    @click="navigator.clipboard?.writeText(@js($freshToken)); copied = true; setTimeout(() => copied = false, 2000)"
                    class="mur-mcp-btn mur-mcp-btn--primary"
                >
                    <span x-show="!copied">{{ __('budget.mcp.copy') }}</span>
                    <span x-show="copied" x-cloak>{{ __('budget.mcp.copied') }}</span>
                </button>
            </div>
        </div>
    @endif

    {{-- One-time newly created OAuth client credentials banner --}}
    @if (filled($freshOAuthClientId))
        <div class="mur-mcp-alert mur-mcp-alert--info">
            <div class="mur-mcp-alert__head">
                <div>
                    <div class="mur-mcp-alert__title">
                        {{ __('budget.mcp.oauth_client_created_title') }}@if (filled($freshOAuthClientName)) — {{ $freshOAuthClientName }}@endif
                    </div>
                    <p class="mur-mcp-alert__desc">
                        {{ __('budget.mcp.oauth_client_created_warning') }}
                    </p>
                </div>

                <button type="button" wire:click="dismissFreshOAuthClient" class="mur-mcp-link">
                    {{ __('budget.mcp.dismiss') }}
                </button>
            </div>

            <div class="mur-mcp-secrets-stack">
                <div x-data="{ copied: false }" class="mur-mcp-secret-row">
                    <span class="mur-mcp-secret-key">Client ID</span>
                    <code class="mur-mcp-secret-box">{{ $freshOAuthClientId }}</code>
                    <button
                        type="button"
                        @click="navigator.clipboard?.writeText(@js($freshOAuthClientId)); copied = true; setTimeout(() => copied = false, 2000)"
                        class="mur-mcp-btn mur-mcp-btn--info"
                    >
                        <span x-show="!copied">{{ __('budget.mcp.copy') }}</span>
                        <span x-show="copied" x-cloak>{{ __('budget.mcp.copied') }}</span>
                    </button>
                </div>

                @if (filled($freshOAuthClientSecret))
                    <div x-data="{ copied: false }" class="mur-mcp-secret-row">
                        <span class="mur-mcp-secret-key">Client secret</span>
                        <code class="mur-mcp-secret-box">{{ $freshOAuthClientSecret }}</code>
                        <button
                            type="button"
                            @click="navigator.clipboard?.writeText(@js($freshOAuthClientSecret)); copied = true; setTimeout(() => copied = false, 2000)"
                            class="mur-mcp-btn mur-mcp-btn--info"
                        >
                            <span x-show="!copied">{{ __('budget.mcp.copy') }}</span>
                            <span x-show="copied" x-cloak>{{ __('budget.mcp.copied') }}</span>
                        </button>
                    </div>
                @endif
            </div>
        </div>
    @endif

    {{-- Active tokens list --}}
    <div class="mur-mcp-block">
        <div class="mur-mcp-block__head">
            <span class="mur-mcp-block__title">{{ __('budget.mcp.tokens_list_label') }}</span>
            @if ($tokens !== [])
                <span class="mur-mcp-count">{{ count($tokens) }}</span>
            @endif
        </div>

        @if ($tokens === [])
            <div class="mur-mcp-empty">
                {{ __('budget.mcp.no_tokens') }}
            </div>
        @else
            <div class="mur-mcp-list">
                @foreach ($tokens as $token)
                    <div class="mur-mcp-item">
                        <div class="mur-mcp-min0">
                            <div class="mur-mcp-item__head">
                                <span class="mur-mcp-item__name">{{ $token['name'] }}</span>

                                @if ($token['can_write'])
                                    <span class="mur-mcp-badge mur-mcp-badge--write">
                                        {{ __('budget.mcp.badge_read_write') }}
                                    </span>
                                @else
                                    <span class="mur-mcp-badge mur-mcp-badge--read">
                                        {{ __('budget.mcp.badge_read') }}
                                    </span>
                                @endif
                            </div>

                            <div class="mur-mcp-item__meta">
                                <span>
                                    {{ $token['last_used_at'] ? __('budget.mcp.last_used', ['date' => $token['last_used_at']]) : __('budget.mcp.never_used') }}
                                </span>
                                <span class="mur-mcp-dot" aria-hidden="true">·</span>
                                <span>
                                    {{ __('budget.mcp.created_at', ['date' => $token['created_at']]) }}
                                </span>
                            </div>
                        </div>

                        <button
                            type="button"
                            wire:click="revokeMcpToken({{ $token['id'] }})"
                            wire:confirm="{{ __('budget.mcp.revoke_confirm') }}"
                            class="mur-mcp-btn mur-mcp-btn--danger"
                        >
                            {{ __('budget.mcp.revoke_action') }}
                        </button>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    {{-- User-created manual OAuth clients --}}
    @if ($oauthClients !== [])
        <div class="mur-mcp-block">
            <div class="mur-mcp-block__head">
                <span class="mur-mcp-block__title">{{ __('budget.mcp.oauth_clients_list_label') }}</span>
                <span class="mur-mcp-count">{{ count($oauthClients) }}</span>
            </div>

            <div class="mur-mcp-list">
                @foreach ($oauthClients as $client)
                    <div class="mur-mcp-item">
                        <div class="mur-mcp-min0">
                            <div class="mur-mcp-item__head">
                                <span class="mur-mcp-item__name">{{ $client['name'] }}</span>
                            </div>
                            <div class="mur-mcp-item__code">{{ $client['client_id'] }}</div>
                        </div>

                        <button
                            type="button"
                            wire:click="deleteOAuthClient({{ $client['id'] }})"
                            wire:confirm="{{ __('budget.mcp.oauth_delete_confirm') }}"
                            class="mur-mcp-btn mur-mcp-btn--danger"
                        >
                            {{ __('budget.mcp.revoke_action') }}
                        </button>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    {{-- Client config snippet (for Bearer clients) --}}
    <div x-data="{ copied: false }" class="mur-mcp-card">
        <div class="mur-mcp-row mur-mcp-row--tight">
            <span class="mur-mcp-label">{{ __('budget.mcp.config_snippet_label') }}</span>

            <button
                type="button"
                @click="navigator.clipboard?.writeText(@js($configSnippet)); copied = true; setTimeout(() => copied = false, 2000)"
                class="mur-mcp-btn"
            >
                <span x-show="!copied">{{ __('budget.mcp.copy') }}</span>
                <span x-show="copied" x-cloak class="mur-mcp-copied">{{ __('budget.mcp.copied') }}</span>
            </button>
        </div>

        <pre class="mur-mcp-pre"><code>{{ $configSnippet }}</code></pre>
    </div>
</div>

<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('budget.mcp.oauth_consent.page_title') }} — PurrBudget</title>
    <style>
        :root {
            color-scheme: light dark;
            --bg: #f6f7f5;
            --card: #ffffff;
            --card-border: #e5e7eb;
            --text: #111827;
            --muted: #6b7280;
            --soft-bg: #f3f4f6;
            --accent: #4d9a34;
            --accent-hover: #3f8129;
            --accent-soft: rgba(77, 154, 52, 0.12);
            --accent-border: rgba(77, 154, 52, 0.45);
            --danger-border: #e5e7eb;
            --danger-text: #374151;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --bg: #0f120e;
                --card: #161b15;
                --card-border: rgba(255, 255, 255, 0.1);
                --text: #f9fafb;
                --muted: #9ca3af;
                --soft-bg: rgba(255, 255, 255, 0.05);
                --accent: #68b848;
                --accent-hover: #58a639;
                --accent-soft: rgba(104, 184, 72, 0.14);
                --accent-border: rgba(104, 184, 72, 0.45);
                --danger-border: rgba(255, 255, 255, 0.14);
                --danger-text: #d1d5db;
            }
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            background: var(--bg);
            color: var(--text);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, sans-serif;
            line-height: 1.5;
        }
        .card {
            width: 100%;
            max-width: 460px;
            background: var(--card);
            border: 1px solid var(--card-border);
            border-radius: 18px;
            padding: 28px;
            box-shadow: 0 20px 45px rgba(0, 0, 0, 0.12);
        }
        .brand {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-weight: 700;
            font-size: 14px;
            color: var(--accent);
            margin-bottom: 14px;
        }
        h1 {
            margin: 0 0 6px;
            font-size: 20px;
            font-weight: 700;
            letter-spacing: -0.01em;
        }
        .subtitle {
            margin: 0 0 18px;
            font-size: 13.5px;
            color: var(--muted);
        }
        .meta {
            background: var(--soft-bg);
            border: 1px solid var(--card-border);
            border-radius: 12px;
            padding: 12px 14px;
            margin-bottom: 18px;
            font-size: 13px;
            display: grid;
            gap: 6px;
        }
        .meta-row {
            display: flex;
            justify-content: space-between;
            gap: 12px;
        }
        .meta-label { color: var(--muted); }
        .meta-value { font-weight: 600; text-align: right; word-break: break-word; }
        .group-label {
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--muted);
            margin-bottom: 10px;
        }
        .option {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 12px;
            border-radius: 12px;
            border: 1px solid var(--card-border);
            margin-bottom: 10px;
            cursor: pointer;
            transition: border-color 0.15s ease, background 0.15s ease;
        }
        .option:has(input:checked) {
            border-color: var(--accent-border);
            background: var(--accent-soft);
        }
        .option input {
            margin-top: 3px;
            accent-color: var(--accent);
        }
        .option-title {
            font-size: 14px;
            font-weight: 600;
            display: block;
        }
        .option-desc {
            font-size: 12.5px;
            color: var(--muted);
            display: block;
            margin-top: 2px;
        }
        .actions {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-top: 18px;
        }
        button {
            appearance: none;
            border-radius: 10px;
            padding: 11px 16px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.15s ease, opacity 0.15s ease;
        }
        .btn-approve {
            border: none;
            background: var(--accent);
            color: #ffffff;
        }
        .btn-approve:hover { background: var(--accent-hover); }
        .btn-deny {
            background: transparent;
            border: 1px solid var(--danger-border);
            color: var(--danger-text);
        }
        .btn-deny:hover { background: var(--soft-bg); }
        .footnote {
            margin-top: 14px;
            font-size: 12px;
            color: var(--muted);
            text-align: center;
        }
    </style>
</head>
<body>
    <main class="card">
        <div class="brand">🐾 PurrBudget MCP</div>
        <h1>{{ __('budget.mcp.oauth_consent.heading', ['client' => $client->name]) }}</h1>
        <p class="subtitle">{{ __('budget.mcp.oauth_consent.subtitle') }}</p>

        <div class="meta">
            <div class="meta-row">
                <span class="meta-label">{{ __('budget.mcp.oauth_consent.signed_in_as') }}</span>
                <span class="meta-value">{{ $user->name }} ({{ $user->email }})</span>
            </div>
            <div class="meta-row">
                <span class="meta-label">{{ __('budget.mcp.oauth_consent.redirect_to') }}</span>
                <span class="meta-value">{{ $redirectHost }}</span>
            </div>
        </div>

        <form method="POST" action="{{ route('mcp.oauth.authorize.approve') }}">
            @csrf
            <input type="hidden" name="response_type" value="code">
            <input type="hidden" name="client_id" value="{{ $client->client_id }}">
            <input type="hidden" name="redirect_uri" value="{{ $redirectUri }}">
            @if (filled($state))
                <input type="hidden" name="state" value="{{ $state }}">
            @endif
            @if (filled($scope))
                <input type="hidden" name="scope" value="{{ $scope }}">
            @endif
            @if (filled($codeChallenge))
                <input type="hidden" name="code_challenge" value="{{ $codeChallenge }}">
            @endif
            @if (filled($codeChallengeMethod))
                <input type="hidden" name="code_challenge_method" value="{{ $codeChallengeMethod }}">
            @endif
            @if (filled($resource))
                <input type="hidden" name="resource" value="{{ $resource }}">
            @endif

            <div class="group-label">{{ __('budget.mcp.oauth_consent.choose_access') }}</div>

            <label class="option">
                <input type="radio" name="access_level" value="read" @checked($defaultAccessLevel === 'read')>
                <span>
                    <span class="option-title">{{ __('budget.mcp.oauth_consent.read_title') }}</span>
                    <span class="option-desc">{{ __('budget.mcp.oauth_consent.read_desc') }}</span>
                </span>
            </label>

            <label class="option">
                <input type="radio" name="access_level" value="read_write" @checked($defaultAccessLevel === 'read_write')>
                <span>
                    <span class="option-title">{{ __('budget.mcp.oauth_consent.write_title') }}</span>
                    <span class="option-desc">{{ __('budget.mcp.oauth_consent.write_desc') }}</span>
                </span>
            </label>

            <div class="actions">
                <button type="submit" name="decision" value="deny" class="btn-deny">
                    {{ __('budget.mcp.oauth_consent.deny') }}
                </button>
                <button type="submit" name="decision" value="approve" class="btn-approve">
                    {{ __('budget.mcp.oauth_consent.approve') }}
                </button>
            </div>
        </form>

        <p class="footnote">{{ __('budget.mcp.oauth_consent.revoke_note') }}</p>
    </main>
</body>
</html>

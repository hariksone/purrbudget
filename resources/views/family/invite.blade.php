<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('budget.family.invite_page_title') }} — {{ __('budget.logo.pur').__('budget.logo.budget') }}</title>
</head>
<body style="margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f5f5f4; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; color: #1c1917; padding: 24px;">
    <div style="width: 100%; max-width: 440px; background: #ffffff; border: 1px solid #e7e5e4; border-radius: 24px; padding: 28px; box-shadow: 0 12px 32px -20px rgba(0, 0, 0, 0.16); text-align: center;">
        <div style="font-size: 20px; font-weight: 800; margin-bottom: 16px;">
            <span style="color: #4d7c3f">{{ __('budget.logo.pur') }}</span>{{ __('budget.logo.budget') }}
        </div>

        @if (! $isValid || ! $invitation?->family)
            <h1 style="margin: 0 0 8px; font-size: 18px;">{{ __('budget.family.invite_invalid_heading') }}</h1>
            <p style="margin: 0 0 20px; font-size: 14px; color: #57534e; line-height: 1.5;">
                {{ __('budget.family.invite_invalid') }}
            </p>
            <a
                href="{{ url('/') }}"
                style="display: inline-block; padding: 10px 18px; border-radius: 12px; background: #4d7c3f; color: #ffffff; text-decoration: none; font-size: 14px; font-weight: 600;"
            >
                {{ __('budget.family.go_to_app') }}
            </a>
        @else
            <h1 style="margin: 0 0 8px; font-size: 18px;">
                {{ __('budget.family.invite_heading', ['family' => $invitation->family->name]) }}
            </h1>
            <p style="margin: 0 0 20px; font-size: 14px; color: #57534e; line-height: 1.5;">
                {{ __('budget.family.invite_details', [
                    'inviter' => $invitation->inviter?->name ?? 'PurrBudget',
                    'role' => __('budget.family.roles.'.$invitation->role),
                ]) }}
            </p>

            @if (! $user)
                <a
                    href="{{ url('/login') }}"
                    style="display: inline-block; width: 100%; box-sizing: border-box; padding: 11px 18px; border-radius: 12px; background: #4d7c3f; color: #ffffff; text-decoration: none; font-size: 14px; font-weight: 600;"
                >
                    {{ __('budget.family.sign_in_to_accept') }}
                </a>
            @elseif ($alreadyInFamily)
                <p style="margin: 0 0 18px; padding: 12px; border-radius: 12px; background: #fef3c7; color: #92400e; font-size: 13px;">
                    {{ __('budget.family.already_in_family') }}
                </p>
                <a
                    href="{{ url('/family') }}"
                    style="display: inline-block; padding: 10px 18px; border-radius: 12px; background: #4d7c3f; color: #ffffff; text-decoration: none; font-size: 14px; font-weight: 600;"
                >
                    {{ __('budget.family.open_family_settings') }}
                </a>
            @else
                <form method="POST" action="{{ route('family.invitations.accept', ['token' => $invitation->token]) }}">
                    @csrf
                    <button
                        type="submit"
                        style="width: 100%; border: 0; padding: 11px 18px; border-radius: 12px; background: #4d7c3f; color: #ffffff; font-size: 14px; font-weight: 600; cursor: pointer;"
                    >
                        {{ __('budget.family.accept_invite_button') }}
                    </button>
                </form>
            @endif
        @endif
    </div>
</body>
</html>

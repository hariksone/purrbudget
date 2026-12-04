<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <title>{{ __('budget.reports.title', ['from' => $summary['period_from'], 'to' => $summary['period_to']]) }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; color: #1c1917; background: #f5f5f4; padding: 24px;">
    <div style="max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 16px; padding: 24px; border: 1px solid #e7e5e4;">
        <h2 style="margin: 0 0 8px; color: #4d7c3f;">
            {{ __('budget.reports.title', ['from' => $summary['period_from'], 'to' => $summary['period_to']]) }}
        </h2>
        @if (! empty($summary['family_name']))
            <p style="margin: 0 0 8px; color: #4d7c3f; font-size: 13px; font-weight: 600;">
                👨‍👩‍👧 {{ $summary['family_name'] }}
            </p>
        @endif
        <p style="margin: 0 0 20px; color: #57534e; font-size: 14px;">
            {{ __('budget.reports.greeting', ['name' => $user->name]) }}
        </p>

        <table style="width: 100%; border-collapse: collapse; margin-bottom: 20px;">
            <tr>
                <td style="padding: 8px 0; border-bottom: 1px solid #f5f5f4;">{{ __('budget.transaction_types.income') }}</td>
                <td style="padding: 8px 0; border-bottom: 1px solid #f5f5f4; text-align: right; font-weight: 700; color: #15803d;">
                    {{ $summary['income_primary'] }}
                    @if ($summary['income_secondary'])
                        <span style="font-weight: 400; color: #78716c;">({{ $summary['income_secondary'] }})</span>
                    @endif
                </td>
            </tr>
            <tr>
                <td style="padding: 8px 0; border-bottom: 1px solid #f5f5f4;">{{ __('budget.transaction_types.expense') }}</td>
                <td style="padding: 8px 0; border-bottom: 1px solid #f5f5f4; text-align: right; font-weight: 700; color: #b91c1c;">
                    {{ $summary['expenses_primary'] }}
                    @if ($summary['expenses_secondary'])
                        <span style="font-weight: 400; color: #78716c;">({{ $summary['expenses_secondary'] }})</span>
                    @endif
                </td>
            </tr>
            @if ($summary['net_formatted'])
                <tr>
                    <td style="padding: 8px 0;">{{ __('budget.dashboard.net_cashflow') }}</td>
                    <td style="padding: 8px 0; text-align: right; font-weight: 700;">{{ $summary['net_formatted'] }}</td>
                </tr>
            @endif
        </table>

        @if ($summary['top_categories'] !== [])
            <h3 style="margin: 0 0 8px; font-size: 15px;">{{ __('budget.reports.top_expenses') }}</h3>
            <ul style="margin: 0 0 20px; padding-left: 18px; color: #44403c; font-size: 14px;">
                @foreach ($summary['top_categories'] as $entry)
                    <li style="margin-bottom: 4px;">{{ $entry['label'] }}: <strong>{{ $entry['amount_formatted'] }}</strong></li>
                @endforeach
            </ul>
        @endif

        @if ($summary['budget_alerts'] !== [])
            <h3 style="margin: 0 0 8px; font-size: 15px; color: #b91c1c;">{{ __('budget.reports.budget_alerts') }}</h3>
            <ul style="margin: 0 0 20px; padding-left: 18px; color: #44403c; font-size: 14px;">
                @foreach ($summary['budget_alerts'] as $alert)
                    <li style="margin-bottom: 4px;">
                        {{ $alert['category'] }}: {{ $alert['spent_formatted'] }} / {{ $alert['limit_formatted'] }}
                        ({{ number_format((float) $alert['percentage'], 0) }}%)
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($summary['failed_monobank_accounts'] !== [])
            <p style="margin: 0; padding: 12px; border-radius: 10px; background: #fee2e2; color: #991b1b; font-size: 13px;">
                <strong>{{ __('budget.reports.monobank_issues') }}:</strong>
                {{ implode(', ', $summary['failed_monobank_accounts']) }}
            </p>
        @endif
    </div>
</body>
</html>

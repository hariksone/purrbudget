<?php

namespace App\Support;

class MoneyFormatter
{
    public static function format(float|int|string $amount, ?string $currency = 'UAH'): string
    {
        $formattedAmount = number_format((float) $amount, 2, '.', ' ');
        $normalizedCurrency = strtoupper(trim((string) $currency)) ?: 'UAH';

        if ($normalizedCurrency === 'UAH') {
            return __('budget.common.money', [
                'amount' => $formattedAmount,
            ]);
        }

        return "{$formattedAmount} {$normalizedCurrency}";
    }

    /**
     * @param  array<string, float|int|string>  $totalsByCurrency
     * @return array{primary: string, secondary: ?string}
     */
    public static function formatCurrencyTotals(array $totalsByCurrency, string $fallbackCurrency = 'UAH'): array
    {
        $normalized = [];

        foreach ($totalsByCurrency as $currency => $amount) {
            $code = strtoupper(trim((string) $currency)) ?: 'UAH';
            $normalized[$code] = round(($normalized[$code] ?? 0.0) + (float) $amount, 2);
        }

        if ($normalized === []) {
            return [
                'primary' => static::format(0, $fallbackCurrency),
                'secondary' => null,
            ];
        }

        $nonZero = array_filter($normalized, static fn (float $amount): bool => abs($amount) > 0.00001);
        $entries = $nonZero !== [] ? $nonZero : $normalized;

        uksort($entries, static function (string $left, string $right): int {
            if ($left === 'UAH' && $right !== 'UAH') {
                return -1;
            }

            if ($right === 'UAH' && $left !== 'UAH') {
                return 1;
            }

            return strcmp($left, $right);
        });

        $formatted = [];

        foreach ($entries as $currency => $amount) {
            $formatted[] = static::format($amount, $currency);
        }

        $primary = array_shift($formatted);

        return [
            'primary' => $primary,
            'secondary' => $formatted !== [] ? implode(' · ', $formatted) : null,
        ];
    }
}

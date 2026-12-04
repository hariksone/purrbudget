<?php

namespace App\Services\Currency;

use App\Models\ExchangeRate;
use App\Services\Monobank\MonobankClient;

class CurrencyExchangeService
{
    /**
     * @var array<int, string>
     */
    private const ISO_NUMERIC_MAP = [
        980 => 'UAH',
        840 => 'USD',
        978 => 'EUR',
        826 => 'GBP',
        985 => 'PLN',
        756 => 'CHF',
        203 => 'CZK',
        124 => 'CAD',
        392 => 'JPY',
        752 => 'SEK',
        578 => 'NOK',
        208 => 'DKK',
        949 => 'TRY',
    ];

    public function __construct(
        private readonly MonobankClient $monobankClient,
    ) {}

    /**
     * @return array<string, string>
     */
    public static function supportedBaseCurrencies(): array
    {
        return [
            'UAH' => 'UAH (₴)',
            'USD' => 'USD ($)',
            'EUR' => 'EUR (€)',
            'PLN' => 'PLN (zł)',
            'GBP' => 'GBP (£)',
            'CHF' => 'CHF',
            'CZK' => 'CZK',
        ];
    }

    public function syncFromMonobank(): int
    {
        $entries = $this->monobankClient->currencyRates();
        $fetchedAt = now();
        $syncedCount = 0;

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $codeA = (int) ($entry['currencyCodeA'] ?? 0);
            $codeB = (int) ($entry['currencyCodeB'] ?? 0);

            if ($codeB !== 980 || $codeA === 980 || ! isset(self::ISO_NUMERIC_MAP[$codeA])) {
                continue;
            }

            $buyRate = isset($entry['rateBuy']) && (float) $entry['rateBuy'] > 0 ? (float) $entry['rateBuy'] : null;
            $sellRate = isset($entry['rateSell']) && (float) $entry['rateSell'] > 0 ? (float) $entry['rateSell'] : null;
            $crossRate = isset($entry['rateCross']) && (float) $entry['rateCross'] > 0 ? (float) $entry['rateCross'] : null;

            $rateToUah = match (true) {
                $crossRate !== null => $crossRate,
                $buyRate !== null && $sellRate !== null => ($buyRate + $sellRate) / 2,
                $sellRate !== null => $sellRate,
                $buyRate !== null => $buyRate,
                default => null,
            };

            if ($rateToUah === null || $rateToUah <= 0) {
                continue;
            }

            ExchangeRate::query()->updateOrCreate(
                ['currency' => self::ISO_NUMERIC_MAP[$codeA]],
                [
                    'rate_to_uah' => round($rateToUah, 6),
                    'buy_rate' => $buyRate !== null ? round($buyRate, 6) : null,
                    'sell_rate' => $sellRate !== null ? round($sellRate, 6) : null,
                    'source' => 'monobank',
                    'fetched_at' => $fetchedAt,
                ],
            );

            $syncedCount++;
        }

        return $syncedCount;
    }

    /**
     * @return array<string, float>
     */
    public function ratesToUah(): array
    {
        $rates = ['UAH' => 1.0];

        ExchangeRate::query()
            ->get(['currency', 'rate_to_uah'])
            ->each(function (ExchangeRate $rate) use (&$rates): void {
                $code = strtoupper(trim((string) $rate->currency));
                $value = (float) $rate->rate_to_uah;

                if ($code !== '' && $value > 0) {
                    $rates[$code] = $value;
                }
            });

        return $rates;
    }

    /**
     * @param  array<string, float>|null  $ratesToUah
     */
    public function convert(
        float|int|string $amount,
        string $fromCurrency,
        string $toCurrency,
        ?array $ratesToUah = null,
    ): ?float {
        $from = strtoupper(trim($fromCurrency)) ?: 'UAH';
        $to = strtoupper(trim($toCurrency)) ?: 'UAH';
        $numericAmount = (float) $amount;

        if ($from === $to) {
            return round($numericAmount, 2);
        }

        $rates = $ratesToUah ?? $this->ratesToUah();
        $fromRate = $rates[$from] ?? null;
        $toRate = $rates[$to] ?? null;

        if ($fromRate === null || $toRate === null || $fromRate <= 0 || $toRate <= 0) {
            return null;
        }

        return round(($numericAmount * $fromRate) / $toRate, 2);
    }

    /**
     * @param  array<string, float|int|string>  $totalsByCurrency
     * @param  array<string, float>|null  $ratesToUah
     */
    public function convertTotalsToBaseCurrency(
        array $totalsByCurrency,
        string $baseCurrency,
        ?array $ratesToUah = null,
    ): ?float {
        $rates = $ratesToUah ?? $this->ratesToUah();
        $sum = 0.0;

        foreach ($totalsByCurrency as $currency => $amount) {
            $numericAmount = (float) $amount;

            if (abs($numericAmount) <= 0.00001) {
                continue;
            }

            $converted = $this->convert($numericAmount, (string) $currency, $baseCurrency, $rates);

            if ($converted === null) {
                return null;
            }

            $sum += $converted;
        }

        return round($sum, 2);
    }
}

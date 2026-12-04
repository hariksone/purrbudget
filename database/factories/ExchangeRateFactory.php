<?php

namespace Database\Factories;

use App\Models\ExchangeRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExchangeRate>
 */
class ExchangeRateFactory extends Factory
{
    public function definition(): array
    {
        return [
            'currency' => fake()->unique()->randomElement(['USD', 'EUR', 'GBP', 'PLN', 'CHF', 'CZK']),
            'rate_to_uah' => fake()->randomFloat(4, 10, 55),
            'buy_rate' => null,
            'sell_rate' => null,
            'source' => 'monobank',
            'fetched_at' => now(),
        ];
    }
}

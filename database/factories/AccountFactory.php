<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Account>
 */
class AccountFactory extends Factory
{
    public function definition(): array
    {
        $openingBalance = fake()->randomFloat(2, 0, 15000);

        return [
            'user_id' => User::factory(),
            'name' => fake()->randomElement([
                'Готівка',
                'Картка monobank',
                'Скарбничка',
            ]),
            'type' => fake()->randomElement(['cash', 'card', 'bank', 'savings']),
            'currency' => 'UAH',
            'opening_balance' => $openingBalance,
            'balance' => $openingBalance,
            'credit_limit' => 0,
            'is_archived' => false,
        ];
    }
}

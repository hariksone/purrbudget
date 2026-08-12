<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Transaction>
 */
class TransactionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'account_id' => fn (array $attributes): int => Account::factory()->create([
                'user_id' => $attributes['user_id'],
            ])->getKey(),
            'category_id' => fn (array $attributes): int => Category::factory()->create([
                'user_id' => $attributes['user_id'],
            ])->getKey(),
            'created_by' => fn (array $attributes): int => $attributes['user_id'],
            'transfer_destination_account_id' => null,
            'type' => fake()->randomElement(['expense', 'income']),
            'amount' => fake()->randomFloat(2, 50, 5000),
            'note' => fake()->sentence(),
            'happened_at' => fake()->dateTimeBetween('-1 month'),
        ];
    }
}

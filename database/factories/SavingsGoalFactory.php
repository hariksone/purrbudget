<?php

namespace Database\Factories;

use App\Models\SavingsGoal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavingsGoal>
 */
class SavingsGoalFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'account_id' => null,
            'name' => fake()->words(2, true),
            'target_amount' => fake()->randomFloat(2, 5000, 50000),
            'current_amount' => fake()->randomFloat(2, 0, 4000),
            'currency' => 'UAH',
            'target_date' => now()->addMonths(6)->toDateString(),
            'external_source' => null,
            'external_id' => null,
            'sync_token' => null,
            'last_synced_at' => null,
            'is_completed' => false,
        ];
    }
}

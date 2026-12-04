<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Category;
use App\Models\RecurringTransaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecurringTransaction>
 */
class RecurringTransactionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'account_id' => Account::factory(),
            'transfer_destination_account_id' => null,
            'category_id' => Category::factory(),
            'name' => fake()->words(2, true),
            'type' => 'expense',
            'amount' => fake()->randomFloat(2, 100, 5000),
            'frequency' => 'monthly',
            'interval' => 1,
            'next_run_at' => now()->addDays(3)->toDateString(),
            'last_run_at' => null,
            'auto_create' => false,
            'is_active' => true,
            'note' => null,
        ];
    }
}

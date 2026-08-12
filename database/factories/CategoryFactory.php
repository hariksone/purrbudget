<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'system_key' => null,
            'name' => fake()->randomElement([
                'Продукти',
                'Транспорт',
                'Розваги',
                'Зарплата',
            ]),
            'type' => fake()->randomElement(['expense', 'income']),
            'color' => fake()->hexColor(),
            'icon' => fake()->randomElement(['heroicon-o-shopping-cart', 'heroicon-o-banknotes', 'heroicon-o-home']),
            'parent_id' => null,
        ];
    }
}

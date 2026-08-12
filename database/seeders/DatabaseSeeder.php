<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Categories\SpaceCategoryService;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $user = User::factory()->create([
            'name' => 'Адмін МурБюджету',
            'email' => 'admin@murbudget.test',
            'password' => 'password',
        ]);

        app(SpaceCategoryService::class)->ensureDefaultCategories($user);

        $cashAccount = Account::query()->create([
            'user_id' => $user->id,
            'name' => 'Готівка',
            'type' => 'cash',
            'currency' => 'UAH',
            'opening_balance' => 1500,
            'balance' => 1500,
            'is_archived' => false,
        ]);

        $cardAccount = Account::query()->create([
            'user_id' => $user->id,
            'name' => 'Картка',
            'type' => 'card',
            'currency' => 'UAH',
            'opening_balance' => 12000,
            'balance' => 12000,
            'is_archived' => false,
        ]);

        $groceriesCategory = Category::query()
            ->where('user_id', $user->id)
            ->where('system_key', 'expense_groceries')
            ->firstOrFail();

        $salaryCategory = Category::query()
            ->where('user_id', $user->id)
            ->where('system_key', 'income_salary')
            ->firstOrFail();

        Transaction::query()->create([
            'user_id' => $user->id,
            'account_id' => $cardAccount->id,
            'category_id' => $salaryCategory->id,
            'created_by' => $user->id,
            'type' => 'income',
            'amount' => 32000,
            'note' => 'Щомісячна зарплата',
            'happened_at' => now()->subDays(5),
        ]);

        Transaction::query()->create([
            'user_id' => $user->id,
            'account_id' => $cashAccount->id,
            'category_id' => $groceriesCategory->id,
            'created_by' => $user->id,
            'type' => 'expense',
            'amount' => 1850,
            'note' => 'Закупка в супермаркеті',
            'happened_at' => now()->subDays(2),
        ]);
    }
}

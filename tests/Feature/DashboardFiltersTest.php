<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\AccountsBalanceOverview;
use App\Filament\Widgets\BudgetOverview;
use App\Filament\Widgets\ExpensesByCategoryChart;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('dashboard filters do not persist between visits', function () {
    expect((new Dashboard)->persistsFiltersInSession())->toBeFalse();
});

test('dashboard widgets apply the selected period account and category filters', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $selectedAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Selected account',
        'balance' => 100,
    ]);
    $otherAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Other account',
        'balance' => 250,
    ]);
    $selectedCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Selected category',
    ]);
    $otherCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Other category',
    ]);
    $foreignCategory = Category::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Foreign category',
    ]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $selectedAccount->id,
        'category_id' => $selectedCategory->id,
        'type' => 'income',
        'amount' => 100,
        'happened_at' => '2026-08-10',
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $selectedAccount->id,
        'category_id' => $selectedCategory->id,
        'type' => 'expense',
        'amount' => 40,
        'happened_at' => '2026-08-11',
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $otherAccount->id,
        'category_id' => $otherCategory->id,
        'type' => 'expense',
        'amount' => 250,
        'happened_at' => '2026-08-11',
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $selectedAccount->id,
        'category_id' => $foreignCategory->id,
        'type' => 'expense',
        'amount' => 999,
        'happened_at' => '2026-08-11',
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $selectedAccount->id,
        'category_id' => $selectedCategory->id,
        'type' => 'expense',
        'amount' => 500,
        'happened_at' => '2026-07-31',
    ]);

    $filters = [
        'date_from' => '2026-08-01',
        'date_to' => '2026-08-31',
        'account_id' => $selectedAccount->id,
        'category_id' => $selectedCategory->id,
    ];

    $this->actingAs($user);

    Livewire::test(BudgetOverview::class, ['pageFilters' => $filters])
        ->assertSee('100.00 грн')
        ->assertSee('40.00 грн')
        ->assertDontSee('250.00 грн')
        ->assertDontSee('999.00 грн')
        ->assertDontSee('500.00 грн');

    Livewire::test(AccountsBalanceOverview::class, ['pageFilters' => $filters])
        ->assertSee('Selected account')
        ->assertDontSee('Other account');

    Livewire::test(ExpensesByCategoryChart::class, ['pageFilters' => $filters])
        ->assertSee('Selected category')
        ->assertDontSee('Other category');
});

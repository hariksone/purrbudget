<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\AccountsBalanceOverview;
use App\Filament\Widgets\BudgetOverview;
use App\Filament\Widgets\ExpensesByCategoryChart;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\MoneyFormatter;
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
        ->assertSee(MoneyFormatter::format(100))
        ->assertSee(MoneyFormatter::format(40))
        ->assertDontSee(MoneyFormatter::format(250))
        ->assertDontSee(MoneyFormatter::format(999))
        ->assertDontSee(MoneyFormatter::format(500));

    Livewire::test(AccountsBalanceOverview::class, ['pageFilters' => $filters])
        ->assertSee('Selected account')
        ->assertDontSee('Other account');

    Livewire::test(ExpensesByCategoryChart::class, ['pageFilters' => $filters])
        ->assertSee('Selected category')
        ->assertDontSee('Other category');
});

test('dashboard widgets display multi-currency totals separately without mixing currencies', function () {
    $user = User::factory()->create();

    $uahAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'UAH Card',
        'currency' => 'UAH',
        'opening_balance' => 1000,
        'balance' => 1000,
    ]);
    $usdAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'USD Card',
        'currency' => 'USD',
        'opening_balance' => 250,
        'balance' => 250,
    ]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $uahAccount->id,
        'created_by' => $user->id,
        'type' => 'income',
        'amount' => 500,
        'happened_at' => now(),
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $usdAccount->id,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 45,
        'happened_at' => now(),
    ]);

    $this->actingAs($user);

    Livewire::test(BudgetOverview::class)
        ->assertSee(MoneyFormatter::format(1500, 'UAH'))
        ->assertSee('205.00 USD')
        ->assertSee(MoneyFormatter::format(500, 'UAH'))
        ->assertSee('45.00 USD')
        ->assertDontSee(MoneyFormatter::format(1705, 'UAH'));

    Livewire::test(AccountsBalanceOverview::class)
        ->assertSee(MoneyFormatter::format(1500, 'UAH'))
        ->assertSee('205.00 USD');
});

<?php

use App\Filament\Widgets\BudgetOverview;
use App\Filament\Widgets\CashflowTrendChart;
use App\Filament\Widgets\ExpensesByCategoryChart;
use App\Models\Account;
use App\Models\Category;
use App\Models\ExchangeRate;
use App\Models\Transaction;
use App\Models\User;
use App\Support\MoneyFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('budget overview computes unified net worth in base currency and period comparison percentages', function () {
    ExchangeRate::factory()->create([
        'currency' => 'USD',
        'rate_to_uah' => 40.0,
    ]);

    $user = User::factory()->create([
        'base_currency' => 'UAH',
    ]);

    $uahAccount = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'UAH',
        'opening_balance' => 1000,
        'balance' => 1000,
    ]);
    $usdAccount = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'USD',
        'opening_balance' => 100,
        'balance' => 100,
    ]);

    // Previous month: income 1000 UAH, expense 500 UAH
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $uahAccount->id,
        'type' => 'income',
        'amount' => 1000,
        'happened_at' => now()->subMonthNoOverflow()->startOfMonth()->addDays(5),
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $uahAccount->id,
        'type' => 'expense',
        'amount' => 500,
        'happened_at' => now()->subMonthNoOverflow()->startOfMonth()->addDays(6),
    ]);

    // Current month: income 1500 UAH (+50%), expense 400 UAH (-20%)
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $uahAccount->id,
        'type' => 'income',
        'amount' => 1500,
        'happened_at' => now()->startOfMonth()->addDay(),
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $uahAccount->id,
        'type' => 'expense',
        'amount' => 400,
        'happened_at' => now()->startOfMonth()->addDays(2),
    ]);

    // UAH balance = 1000 + 1000 - 500 + 1500 - 400 = 2600 UAH; USD balance = 100 USD = 4000 UAH; Net Worth = 6600 UAH
    $this->actingAs($user);

    Livewire::test(BudgetOverview::class)
        ->assertSee(MoneyFormatter::format(6600, 'UAH'))
        ->assertSee('100.00 USD')
        ->assertSee('+50%')
        ->assertSee('-20%');
});

test('cashflow trend chart builds monthly income expense and net series converted to base currency', function () {
    ExchangeRate::factory()->create([
        'currency' => 'USD',
        'rate_to_uah' => 40.0,
    ]);

    $user = User::factory()->create([
        'base_currency' => 'UAH',
    ]);

    $uahAccount = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'UAH',
    ]);
    $usdAccount = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'USD',
    ]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $uahAccount->id,
        'type' => 'income',
        'amount' => 10000,
        'happened_at' => '2026-08-10 10:00:00',
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $usdAccount->id,
        'type' => 'expense',
        'amount' => 100, // 4000 UAH
        'happened_at' => '2026-08-12 10:00:00',
    ]);

    $this->actingAs($user);

    $widget = new class extends CashflowTrendChart
    {
        /** @return array<string, mixed> */
        public function exposedData(): array
        {
            return $this->getData();
        }
    };
    $widget->pageFilters = ['date_to' => '2026-08-31'];
    $widget->filter = '6';

    $data = $widget->exposedData();

    expect($data['labels'])->toHaveCount(6)
        ->and($data['datasets'])->toHaveCount(3)
        ->and(end($data['datasets'][0]['data']))->toBe(10000.0)
        ->and(end($data['datasets'][1]['data']))->toBe(4000.0)
        ->and(end($data['datasets'][2]['data']))->toBe(6000.0);

    $widget->filter = '12';
    expect($widget->exposedData()['labels'])->toHaveCount(12);
});

test('expenses by category chart supports base currency conversion and single currency filter', function () {
    ExchangeRate::factory()->create([
        'currency' => 'USD',
        'rate_to_uah' => 40.0,
    ]);

    $user = User::factory()->create([
        'base_currency' => 'UAH',
    ]);

    $uahAccount = Account::factory()->create(['user_id' => $user->id, 'currency' => 'UAH']);
    $usdAccount = Account::factory()->create(['user_id' => $user->id, 'currency' => 'USD']);

    $travelCategory = Category::factory()->create(['user_id' => $user->id, 'name' => 'Travel Custom', 'type' => 'expense']);
    $foodCategory = Category::factory()->create(['user_id' => $user->id, 'name' => 'Food Custom', 'type' => 'expense']);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $usdAccount->id,
        'category_id' => $travelCategory->id,
        'type' => 'expense',
        'amount' => 100, // 4000 UAH
        'happened_at' => now(),
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $uahAccount->id,
        'category_id' => $foodCategory->id,
        'type' => 'expense',
        'amount' => 1500,
        'happened_at' => now(),
    ]);

    $this->actingAs($user);

    $chart = new class extends ExpensesByCategoryChart
    {
        /** @return array<string, mixed> */
        public function exposedData(): array
        {
            return $this->getData();
        }
    };

    $chart->filter = 'base';
    $baseData = $chart->exposedData();

    expect($baseData['labels'])->toBe(['Travel Custom', 'Food Custom'])
        ->and($baseData['datasets'][0]['data'])->toBe([4000.0, 1500.0]);

    $chart->filter = 'USD';
    $usdData = $chart->exposedData();

    expect($usdData['labels'])->toBe(['Travel Custom'])
        ->and($usdData['datasets'][0]['data'])->toBe([100.0]);
});

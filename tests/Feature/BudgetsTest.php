<?php

use App\Filament\Resources\Budgets\Pages\ManageBudgets;
use App\Filament\Widgets\BudgetsProgressOverview;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budgets\BudgetProgressService;
use App\Support\MoneyFormatter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('user can manage own expense category budgets with validation and isolation', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $expenseCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Groceries Custom',
        'type' => 'expense',
    ]);
    $incomeCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Bonus Custom',
        'type' => 'income',
    ]);
    $foreignCategory = Category::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Foreign Expense',
        'type' => 'expense',
    ]);

    $foreignBudget = Budget::factory()->create([
        'user_id' => $otherUser->id,
        'category_id' => $foreignCategory->id,
        'amount' => 9999,
    ]);

    $this->actingAs($user)
        ->get('/budgets')
        ->assertSuccessful()
        ->assertDontSee('Foreign Expense');

    Livewire::test(ManageBudgets::class)
        ->callAction('create', [
            'category_id' => $incomeCategory->id,
            'amount' => 5000,
            'currency' => 'UAH',
            'month' => null,
            'is_active' => true,
        ])
        ->assertHasActionErrors(['category_id']);

    Livewire::test(ManageBudgets::class)
        ->callAction('create', [
            'category_id' => $foreignCategory->id,
            'amount' => 5000,
            'currency' => 'UAH',
            'month' => null,
            'is_active' => true,
        ])
        ->assertHasActionErrors(['category_id']);

    Livewire::test(ManageBudgets::class)
        ->callAction('create', [
            'category_id' => $expenseCategory->id,
            'amount' => 5000,
            'currency' => 'uah',
            'month' => null,
            'is_active' => true,
        ])
        ->assertHasNoActionErrors();

    $budget = Budget::query()->where('user_id', $user->id)->where('category_id', $expenseCategory->id)->firstOrFail();

    expect($budget->currency)->toBe('UAH')
        ->and((float) $budget->amount)->toBe(5000.0);

    // Duplicate budget for same category, currency, and month is rejected
    Livewire::test(ManageBudgets::class)
        ->callAction('create', [
            'category_id' => $expenseCategory->id,
            'amount' => 6000,
            'currency' => 'UAH',
            'month' => null,
            'is_active' => true,
        ])
        ->assertHasActionErrors(['category_id']);

    Livewire::test(ManageBudgets::class)
        ->assertCanSeeTableRecords([$budget])
        ->assertCanNotSeeTableRecords([$foreignBudget]);
});

test('budget progress calculates ok warning exceeded statuses prefers month overrides and isolates currencies', function () {
    $user = User::factory()->create();

    $uahAccount = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'UAH',
    ]);
    $usdAccount = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'USD',
    ]);

    $okCategory = Category::factory()->create(['user_id' => $user->id, 'name' => 'Transport Custom', 'type' => 'expense']);
    $warningCategory = Category::factory()->create(['user_id' => $user->id, 'name' => 'Cafe Custom', 'type' => 'expense']);
    $exceededCategory = Category::factory()->create(['user_id' => $user->id, 'name' => 'Shopping Custom', 'type' => 'expense']);

    // Recurring default + month-specific override for Shopping Custom
    Budget::factory()->create([
        'user_id' => $user->id,
        'category_id' => $exceededCategory->id,
        'amount' => 5000,
        'currency' => 'UAH',
        'month' => null,
    ]);
    Budget::factory()->create([
        'user_id' => $user->id,
        'category_id' => $exceededCategory->id,
        'amount' => 1000,
        'currency' => 'UAH',
        'month' => '2026-08',
    ]);
    Budget::factory()->create([
        'user_id' => $user->id,
        'category_id' => $warningCategory->id,
        'amount' => 1000,
        'currency' => 'UAH',
        'month' => null,
    ]);
    Budget::factory()->create([
        'user_id' => $user->id,
        'category_id' => $okCategory->id,
        'amount' => 1000,
        'currency' => 'UAH',
        'month' => null,
    ]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $uahAccount->id,
        'category_id' => $exceededCategory->id,
        'type' => 'expense',
        'amount' => 1200,
        'happened_at' => '2026-08-10 12:00:00',
    ]);
    // USD expense in same category must not pollute UAH budget
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $usdAccount->id,
        'category_id' => $okCategory->id,
        'type' => 'expense',
        'amount' => 900,
        'happened_at' => '2026-08-10 12:00:00',
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $uahAccount->id,
        'category_id' => $warningCategory->id,
        'type' => 'expense',
        'amount' => 850,
        'happened_at' => '2026-08-11 12:00:00',
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $uahAccount->id,
        'category_id' => $okCategory->id,
        'type' => 'expense',
        'amount' => 300,
        'happened_at' => '2026-08-12 12:00:00',
    ]);

    $progress = app(BudgetProgressService::class)->progressForUser(
        $user,
        Carbon::parse('2026-08-01'),
        Carbon::parse('2026-08-31'),
    );

    expect($progress)->toHaveCount(3)
        ->and($progress[0]['budget']->category_id)->toBe($exceededCategory->id)
        ->and($progress[0]['limit'])->toBe(1000.0)
        ->and($progress[0]['spent'])->toBe(1200.0)
        ->and($progress[0]['remaining'])->toBe(-200.0)
        ->and($progress[0]['status'])->toBe('exceeded')
        ->and($progress[1]['budget']->category_id)->toBe($warningCategory->id)
        ->and($progress[1]['status'])->toBe('warning')
        ->and($progress[2]['budget']->category_id)->toBe($okCategory->id)
        ->and($progress[2]['spent'])->toBe(300.0)
        ->and($progress[2]['status'])->toBe('ok');

    $this->actingAs($user);

    Livewire::test(BudgetsProgressOverview::class, [
        'pageFilters' => [
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
        ],
    ])
        ->assertSee('Shopping Custom')
        ->assertSee('120%')
        ->assertSee(MoneyFormatter::format(1200, 'UAH'))
        ->assertSee(MoneyFormatter::format(200, 'UAH'));
});

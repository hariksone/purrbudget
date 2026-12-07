<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Filament\Widgets\BudgetOverview;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Support\MoneyFormatter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('transactions timeline renders daily subtotals and supports quick period chips', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Kyiv']);
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'UAH',
    ]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 120,
        'note' => 'Сьогоднішня кава',
        'happened_at' => now(),
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 230,
        'note' => 'Сьогоднішній обід',
        'happened_at' => now(),
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 999,
        'note' => 'Стара витрата',
        'happened_at' => now()->subMonths(2),
    ]);

    $this->actingAs($user);

    // Timeline renders day header with combined daily subtotal (-350.00)
    $this->get('/transactions')
        ->assertSuccessful()
        ->assertSee('mur-day-header', false)
        ->assertSee('350.00');

    // Transactions page defaults to current month (hides 2-month-old expense)
    $component = Livewire::test(ManageTransactions::class)
        ->assertSee('Сьогоднішня кава')
        ->assertDontSee('Стара витрата');

    expect($component->instance()->activePeriodPreset())->toBe('this_month');

    // Quick period chip "today" keeps today's transactions
    $component->call('applyPeriodPreset', 'today')
        ->assertSee('Сьогоднішня кава')
        ->assertDontSee('Стара витрата');

    expect($component->instance()->activePeriodPreset())->toBe('today');

    $component->call('applyPeriodPreset', 'all')
        ->assertSee('Стара витрата');

    expect($component->instance()->activePeriodPreset())->toBe('all');

    // Dashboard period chips update filters
    $dashboard = Livewire::test(Dashboard::class);
    expect($dashboard->instance()->activePeriodPreset())->toBe('this_month');

    $dashboard->call('applyPeriodPreset', 'last_month');
    expect($dashboard->instance()->activePeriodPreset())->toBe('last_month')
        ->and($dashboard->instance()->filters['date_from'])->not->toBeNull();
});

test('user can quickly change category and create an auto-categorization rule directly from a transaction', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'UAH',
    ]);

    $cafeCategory = Category::query()
        ->where('user_id', $user->id)
        ->where('system_key', 'expense_cafe')
        ->firstOrFail();

    $taxiCategory = Category::query()
        ->where('user_id', $user->id)
        ->where('system_key', 'expense_taxi')
        ->firstOrFail();

    $firstTx = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => null,
        'created_by' => $user->id,
        'type' => 'expense',
        'external_source' => 'monobank',
        'external_id' => 'mono-ux-1',
        'amount' => 150,
        'note' => 'Uklon Kyiv',
        'external_payload' => ['description' => 'Uklon Kyiv', 'mcc' => 4121],
        'happened_at' => now(),
    ]);

    $secondSimilarTx = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => null,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 210,
        'note' => 'Uklon Kyiv Airport',
        'happened_at' => now()->subDay(),
    ]);

    $this->actingAs($user);

    // 1-click quick category change works even on Monobank transactions
    Livewire::test(ManageTransactions::class)
        ->callTableAction('quickCategory', $firstTx, [
            'category_id' => $cafeCategory->id,
        ])
        ->assertHasNoTableActionErrors();

    expect($firstTx->fresh()->category_id)->toBe($cafeCategory->id);

    // 1-click create rule from transaction creates CategoryRule and categorizes matching history
    Livewire::test(ManageTransactions::class)
        ->callTableAction('createRule', $firstTx, [
            'category_id' => $taxiCategory->id,
            'match_text' => 'Uklon Kyiv',
            'mcc' => null,
            'apply_existing' => true,
        ])
        ->assertHasNoTableActionErrors();

    $rule = CategoryRule::query()
        ->where('user_id', $user->id)
        ->where('category_id', $taxiCategory->id)
        ->first();

    expect($rule)->not->toBeNull()
        ->and($rule->match_text)->toBe('Uklon Kyiv')
        ->and($firstTx->fresh()->category_id)->toBe($taxiCategory->id)
        ->and($secondSimilarTx->fresh()->category_id)->toBe($taxiCategory->id);
});

test('dashboard overview displays Safe to Spend per day accounting for budgets and upcoming recurring expenses', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-22 10:00:00', 'UTC')); // 10 days left in December (22..31) in Kyiv

    try {
        $user = User::factory()->create([
            'timezone' => 'Europe/Kyiv',
            'base_currency' => 'UAH',
        ]);
        $account = Account::factory()->create([
            'user_id' => $user->id,
            'type' => 'card',
            'currency' => 'UAH',
            'opening_balance' => 10000,
            'balance' => 10000,
        ]);

        $groceries = Category::query()
            ->where('user_id', $user->id)
            ->where('system_key', 'expense_groceries')
            ->firstOrFail();

        // Budget 3000 - spent 500 - upcoming recurring 500 = 2000 / 10 days = 200.00 per day
        Budget::factory()->create([
            'user_id' => $user->id,
            'category_id' => $groceries->id,
            'amount' => 3000,
            'currency' => 'UAH',
            'month' => null,
            'is_active' => true,
        ]);

        Transaction::factory()->create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'category_id' => $groceries->id,
            'created_by' => $user->id,
            'type' => 'expense',
            'amount' => 500,
            'happened_at' => Carbon::parse('2026-12-10 10:00:00', 'UTC'),
        ]);

        RecurringTransaction::factory()->create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'type' => 'expense',
            'amount' => 500,
            'next_run_at' => '2026-12-28',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(BudgetOverview::class)
            ->assertSee(__('budget.dashboard.safe_to_spend'))
            ->assertSee(MoneyFormatter::format(200, 'UAH'));
    } finally {
        Carbon::setTestNow();
    }
});

<?php

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\RecurringTransaction;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Prunacatalin\FilamentLocaleSwitcher\LocaleSwitchPlugin;

uses(RefreshDatabase::class);

test('authenticated pages render zero-flicker privacy mode bootstrap, topbar toggle, and sensitive money classes', function () {
    $user = User::factory()->create(['locale' => 'uk']);
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Основна картка',
        'currency' => 'UAH',
        'balance' => 12500,
    ]);
    $category = Category::query()->where('user_id', $user->id)->where('system_key', 'expense_groceries')->firstOrFail();

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $category->id,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 450,
        'note' => 'Сільпо',
        'happened_at' => now(),
    ]);
    Budget::factory()->create([
        'user_id' => $user->id,
        'category_id' => $category->id,
        'amount' => 5000,
        'currency' => 'UAH',
    ]);
    SavingsGoal::factory()->create([
        'user_id' => $user->id,
        'name' => 'Відпустка',
        'target_amount' => 25000,
        'current_amount' => 5000,
        'currency' => 'UAH',
    ]);
    RecurringTransaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $category->id,
        'type' => 'expense',
        'name' => 'MEGOGO',
        'amount' => 199,
        'frequency' => 'monthly',
        'interval' => 1,
        'next_run_at' => now()->addDays(5)->toDateString(),
        'is_active' => true,
    ]);

    $this->actingAs($user);

    // Dashboard includes zero-flicker head bootstrap script
    $this->get('/')
        ->assertSuccessful()
        ->assertSee('purrbudget:privacy-mode', false)
        ->assertSee('mur-privacy-mode', false);

    // Topbar switcher renders the Privacy Mode toggle button right next to locale selector
    $topbarHtml = view('filament-locale-switcher::dropdown', [
        'plugin' => app(LocaleSwitchPlugin::class),
        'current' => 'uk',
    ])->render();

    expect($topbarHtml)
        ->toContain('data-privacy-toggle')
        ->toContain('mur-privacy-trigger')
        ->toContain('Alt+H');

    // Transactions & resource tables tag monetary values with mur-sensitive
    foreach (['/transactions', '/accounts', '/budgets', '/savings-goals', '/recurring-transactions'] as $path) {
        $this->get($path)
            ->assertSuccessful()
            ->assertSee('mur-sensitive', false);
    }
});

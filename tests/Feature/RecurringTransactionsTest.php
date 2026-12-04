<?php

use App\Filament\Resources\RecurringTransactions\Pages\ManageRecurringTransactions;
use App\Filament\Widgets\UpcomingRecurringWidget;
use App\Models\Account;
use App\Models\Category;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('user can create recurring transactions and record them in one click', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $account = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Main Card',
        'currency' => 'UAH',
        'opening_balance' => 1000,
        'balance' => 1000,
    ]);
    $foreignAccount = Account::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Foreign Card',
    ]);
    $category = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Subscriptions Custom',
        'type' => 'expense',
    ]);

    $this->actingAs($user)
        ->get('/recurring-transactions')
        ->assertSuccessful();

    Livewire::test(ManageRecurringTransactions::class)
        ->callAction('create', [
            'name' => 'Foreign Test',
            'type' => 'expense',
            'account_id' => $foreignAccount->id,
            'amount' => 250,
            'frequency' => 'monthly',
            'interval' => 1,
            'next_run_at' => '2026-01-31',
            'auto_create' => false,
            'is_active' => true,
        ])
        ->assertHasActionErrors(['account_id']);

    Livewire::test(ManageRecurringTransactions::class)
        ->callAction('create', [
            'name' => 'Netflix Subscription',
            'type' => 'expense',
            'account_id' => $account->id,
            'category_id' => $category->id,
            'amount' => 250,
            'frequency' => 'monthly',
            'interval' => 1,
            'next_run_at' => '2026-01-31',
            'auto_create' => false,
            'is_active' => true,
            'note' => 'Family plan',
        ])
        ->assertHasNoActionErrors();

    $recurring = RecurringTransaction::query()->where('name', 'Netflix Subscription')->firstOrFail();

    expect($recurring->user_id)->toBe($user->id);

    Livewire::test(ManageRecurringTransactions::class)
        ->callTableAction('recordNow', $recurring)
        ->assertNotified();

    expect($recurring->fresh()->next_run_at->toDateString())->toBe('2026-02-28')
        ->and($recurring->fresh()->last_run_at)->not->toBeNull()
        ->and((float) $account->fresh()->balance)->toBe(750.0)
        ->and(Transaction::query()->where('user_id', $user->id)->where('note', 'Family plan')->exists())->toBeTrue();
});

test('upcoming recurring widget displays due payments and records only the current users items', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $ownAccount = Account::factory()->create([
        'user_id' => $user->id,
        'opening_balance' => 5000,
        'balance' => 5000,
    ]);
    $otherAccount = Account::factory()->create([
        'user_id' => $otherUser->id,
        'opening_balance' => 5000,
        'balance' => 5000,
    ]);

    $ownRecurring = RecurringTransaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $ownAccount->id,
        'category_id' => null,
        'name' => 'Home Internet',
        'type' => 'expense',
        'amount' => 300,
        'frequency' => 'weekly',
        'interval' => 2,
        'next_run_at' => now()->addDays(2)->toDateString(),
    ]);
    $otherRecurring = RecurringTransaction::factory()->create([
        'user_id' => $otherUser->id,
        'account_id' => $otherAccount->id,
        'category_id' => null,
        'name' => 'Other Users Rent',
        'amount' => 1000,
        'next_run_at' => now()->addDay()->toDateString(),
    ]);

    $this->actingAs($user);

    Livewire::test(UpcomingRecurringWidget::class)
        ->assertSee('Home Internet')
        ->assertDontSee('Other Users Rent')
        ->call('recordRecurring', $otherRecurring->id)
        ->call('recordRecurring', $ownRecurring->id)
        ->assertNotified();

    expect((float) $ownAccount->fresh()->balance)->toBe(4700.0)
        ->and((float) $otherAccount->fresh()->balance)->toBe(5000.0)
        ->and($ownRecurring->fresh()->next_run_at->toDateString())->toBe(now()->addDays(16)->toDateString());
});

test('due automatic recurring command processes only due active automatic items and is scheduled daily', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'opening_balance' => 2000,
        'balance' => 2000,
    ]);

    $dueAuto = RecurringTransaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => null,
        'name' => 'Auto Spotify',
        'type' => 'expense',
        'amount' => 150,
        'frequency' => 'monthly',
        'interval' => 1,
        'next_run_at' => now()->toDateString(),
        'auto_create' => true,
        'is_active' => true,
    ]);

    // Manual (auto_create = false) must not be auto-created
    RecurringTransaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => null,
        'name' => 'Manual Rent',
        'amount' => 500,
        'next_run_at' => now()->subDay()->toDateString(),
        'auto_create' => false,
        'is_active' => true,
    ]);

    // Future automatic must not be processed yet
    RecurringTransaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => null,
        'name' => 'Future Auto',
        'amount' => 200,
        'next_run_at' => now()->addDays(5)->toDateString(),
        'auto_create' => true,
        'is_active' => true,
    ]);

    $this->artisan('recurring:process-due')
        ->expectsOutput('Processed 1 due recurring transactions.')
        ->assertSuccessful();

    expect(Transaction::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and((float) $account->fresh()->balance)->toBe(1850.0)
        ->and($dueAuto->fresh()->next_run_at->toDateString())->toBe(now()->addMonthNoOverflow()->toDateString());

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($scheduledEvent): bool => str_contains($scheduledEvent->command, 'recurring:process-due'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 8 * * *');
});

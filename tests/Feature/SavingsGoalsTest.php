<?php

use App\Filament\Resources\SavingsGoals\Pages\ManageSavingsGoals;
use App\Filament\Widgets\SavingsGoalsOverview;
use App\Models\Account;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\Monobank\MonobankSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('user can manage manual and account-linked savings goals and contribute funds', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $savingsAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'EUR Reserve',
        'currency' => 'EUR',
        'opening_balance' => 600,
        'balance' => 600,
    ]);
    $foreignAccount = Account::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Foreign Reserve',
    ]);

    $this->actingAs($user)
        ->get('/savings-goals')
        ->assertSuccessful();

    Livewire::test(ManageSavingsGoals::class)
        ->callAction('create', [
            'name' => 'Invalid Linked Goal',
            'account_id' => $foreignAccount->id,
            'target_amount' => 1000,
            'current_amount' => 0,
            'currency' => 'UAH',
            'is_completed' => false,
        ])
        ->assertHasActionErrors(['account_id']);

    Livewire::test(ManageSavingsGoals::class)
        ->callAction('create', [
            'name' => 'Emergency Fund',
            'account_id' => null,
            'target_amount' => 1000,
            'current_amount' => 700,
            'currency' => 'usd',
            'target_date' => '2026-12-31',
            'is_completed' => false,
        ])
        ->assertHasNoActionErrors();

    $manualGoal = SavingsGoal::query()->where('name', 'Emergency Fund')->firstOrFail();

    expect($manualGoal->user_id)->toBe($user->id)
        ->and($manualGoal->currency)->toBe('USD')
        ->and($manualGoal->progressPercentage())->toBe(70.0)
        ->and($manualGoal->remainingAmount())->toBe(300.0);

    Livewire::test(ManageSavingsGoals::class)
        ->callTableAction('contribute', $manualGoal, ['amount' => 350])
        ->assertNotified();

    expect((float) $manualGoal->fresh()->current_amount)->toBe(1050.0)
        ->and($manualGoal->fresh()->is_completed)->toBeTrue();

    $linkedGoal = SavingsGoal::factory()->create([
        'user_id' => $user->id,
        'account_id' => $savingsAccount->id,
        'name' => 'Trip to Alps',
        'target_amount' => 1200,
        'current_amount' => 0,
        'currency' => 'UAH',
        'is_completed' => false,
    ]);

    $linkedGoal->load('account');

    expect($linkedGoal->effectiveCurrentAmount())->toBe(600.0)
        ->and($linkedGoal->effectiveCurrency())->toBe('EUR')
        ->and($linkedGoal->progressPercentage())->toBe(50.0);

    Livewire::test(SavingsGoalsOverview::class)
        ->assertSee('Trip to Alps')
        ->assertSee('600.00 EUR')
        ->assertSee('1 200.00 EUR')
        ->assertSee('50%')
        ->assertDontSee('Emergency Fund');
});

test('monobank jars can be imported and synced as savings goals while preserving custom name and hiding token', function () {
    Http::fakeSequence('https://api.monobank.ua/personal/client-info')
        ->push([
            'name' => 'Іван',
            'jars' => [
                [
                    'id' => 'jar-1',
                    'title' => 'На відпустку',
                    'currencyCode' => 980,
                    'balance' => 1500000,
                    'goal' => 5000000,
                ],
            ],
        ])
        ->push([
            'name' => 'Іван',
            'jars' => [
                [
                    'id' => 'jar-1',
                    'title' => 'На відпустку (нова назва)',
                    'currencyCode' => 980,
                    'balance' => 5000000,
                    'goal' => 5000000,
                ],
            ],
        ]);

    $user = User::factory()->create();
    $syncService = app(MonobankSyncService::class);

    $options = $syncService->getJarOptions('jar-token-1');

    expect($options)->toHaveKey('jar-1')
        ->and($options['jar-1'])->toContain('На відпустку');

    $goal = $syncService->importJar('jar-token-1', 'jar-1', $user->id);

    expect($goal->name)->toBe('На відпустку')
        ->and((float) $goal->current_amount)->toBe(15000.0)
        ->and((float) $goal->target_amount)->toBe(50000.0)
        ->and($goal->currency)->toBe('UAH')
        ->and($goal->is_completed)->toBeFalse()
        ->and($goal->toArray())->not->toHaveKey('sync_token');

    $goal->update(['name' => 'Моя відпустка']);

    // Clear 65s client-info cache so the second HTTP response is fetched
    cache()->flush();

    $this->actingAs($user);

    Livewire::test(SavingsGoalsOverview::class)
        ->assertSee('Моя відпустка')
        ->call('syncMonobankJar', $goal->id)
        ->assertNotified();

    $goal->refresh();

    expect($goal->name)->toBe('Моя відпустка')
        ->and((float) $goal->current_amount)->toBe(50000.0)
        ->and($goal->is_completed)->toBeTrue();
});

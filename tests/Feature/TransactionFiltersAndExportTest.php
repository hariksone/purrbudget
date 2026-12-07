<?php

use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Family\FamilyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('transactions timeline supports search and filters including transfer destinations and uncategorized items', function () {
    $user = User::factory()->create();

    $cashAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Готівка',
    ]);
    $cardAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Mono Black',
    ]);

    $groceriesCategory = Category::query()
        ->where('user_id', $user->id)
        ->where('system_key', 'expense_groceries')
        ->firstOrFail();

    $salaryCategory = Category::query()
        ->where('user_id', $user->id)
        ->where('system_key', 'income_salary')
        ->firstOrFail();

    $groceryExpense = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $cardAccount->id,
        'category_id' => $groceriesCategory->id,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 350,
        'note' => 'АТБ продукти',
        'happened_at' => '2026-08-10 12:00:00',
    ]);

    $uncategorizedExpense = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $cashAccount->id,
        'category_id' => null,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 90,
        'note' => 'Невідома витрата',
        'happened_at' => '2026-08-12 15:00:00',
    ]);

    $salaryIncome = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $cardAccount->id,
        'category_id' => $salaryCategory->id,
        'created_by' => $user->id,
        'type' => 'income',
        'amount' => 25000,
        'note' => 'Зарплата серпень',
        'happened_at' => '2026-08-01 09:00:00',
    ]);

    $transfer = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $cardAccount->id,
        'transfer_destination_account_id' => $cashAccount->id,
        'category_id' => null,
        'created_by' => $user->id,
        'type' => 'transfer',
        'amount' => 1000,
        'note' => 'Зняття готівки',
        'happened_at' => '2026-08-15 18:00:00',
    ]);

    $this->actingAs($user);

    Livewire::test(ManageTransactions::class)
        ->call('applyPeriodPreset', 'all')
        ->searchTable('атб')
        ->assertSee('АТБ продукти')
        ->assertDontSee('Невідома витрата')
        ->assertDontSee('Зарплата серпень')
        ->assertDontSee('Зняття готівки');

    Livewire::test(ManageTransactions::class)
        ->call('applyPeriodPreset', 'all')
        ->filterTable('type', 'income')
        ->assertSee('Зарплата серпень')
        ->assertDontSee('АТБ продукти')
        ->assertDontSee('Невідома витрата')
        ->assertDontSee('Зняття готівки');

    Livewire::test(ManageTransactions::class)
        ->call('applyPeriodPreset', 'all')
        ->filterTable('account_id', $cashAccount->id)
        ->assertSee('Невідома витрата')
        ->assertSee('Зняття готівки')
        ->assertDontSee('АТБ продукти')
        ->assertDontSee('Зарплата серпень');

    Livewire::test(ManageTransactions::class)
        ->call('applyPeriodPreset', 'all')
        ->filterTable('uncategorized')
        ->assertSee('Невідома витрата')
        ->assertDontSee('АТБ продукти')
        ->assertDontSee('Зарплата серпень')
        ->assertDontSee('Зняття готівки');

    Livewire::test(ManageTransactions::class)
        ->filterTable('period', [
            'date_from' => '2026-08-09',
            'date_to' => '2026-08-13',
        ])
        ->assertSee('АТБ продукти')
        ->assertSee('Невідома витрата')
        ->assertDontSee('Зарплата серпень')
        ->assertDontSee('Зняття готівки');
});

test('transactions CSV export respects active filters and query parameters while isolating user data', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $cardAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Main Card',
        'currency' => 'UAH',
    ]);
    $cashAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Cash Wallet',
        'currency' => 'UAH',
    ]);
    $foreignAccount = Account::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Foreign Card',
    ]);

    $cafeCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Coffee',
        'type' => 'expense',
    ]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $cardAccount->id,
        'category_id' => $cafeCategory->id,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 120,
        'note' => 'Morning latte',
        'happened_at' => '2026-08-10 08:30:00',
    ]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $cashAccount->id,
        'category_id' => null,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 55,
        'note' => 'Snack without category',
        'happened_at' => '2026-08-14 14:00:00',
    ]);

    Transaction::factory()->create([
        'user_id' => $otherUser->id,
        'account_id' => $foreignAccount->id,
        'created_by' => $otherUser->id,
        'type' => 'expense',
        'amount' => 120,
        'note' => 'Morning latte foreign',
        'happened_at' => '2026-08-10 08:30:00',
    ]);

    $this->actingAs($user);

    $component = Livewire::test(ManageTransactions::class)
        ->searchTable('latte')
        ->filterTable('type', 'expense')
        ->filterTable('account_id', $cardAccount->id)
        ->filterTable('category_id', $cafeCategory->id)
        ->filterTable('period', [
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-12',
        ]);

    $queryParams = $component->instance()->getCsvExportQueryParameters();

    expect($queryParams)->toEqual([
        'search' => 'latte',
        'type' => 'expense',
        'account_id' => $cardAccount->id,
        'category_id' => $cafeCategory->id,
        'date_from' => '2026-08-01',
        'date_to' => '2026-08-12',
    ]);

    $response = $this->actingAs($user)->get(route('exports.transactions.csv', $queryParams));
    $response->assertDownload();
    $content = $response->streamedContent();

    expect($content)
        ->toContain('Morning latte')
        ->not->toContain('Snack without category')
        ->not->toContain('Morning latte foreign');

    $uncategorizedResponse = $this->actingAs($user)->get(route('exports.transactions.csv', [
        'uncategorized' => 1,
    ]));

    expect($uncategorizedResponse->streamedContent())
        ->toContain('Snack without category')
        ->not->toContain('Morning latte');

    $foreignAccountResponse = $this->actingAs($user)->get(route('exports.transactions.csv', [
        'account_id' => $foreignAccount->id,
    ]));

    expect($foreignAccountResponse->streamedContent())
        ->not->toContain('Morning latte')
        ->not->toContain('Morning latte foreign');
});

test('category filter matches equivalent family system categories and subcategories', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();

    $familyService = app(FamilyService::class);
    $family = $familyService->createFamily($owner, 'Сімʼя');
    $invitation = $familyService->createInvitation($family, $owner, 'editor');
    $familyService->acceptInvitation($invitation, $member);

    $sharedAccount = Account::factory()->create([
        'user_id' => $owner->id,
        'family_id' => $family->id,
        'name' => 'Сімейна картка',
    ]);

    $ownerTaxi = Category::query()
        ->where('user_id', $owner->id)
        ->where('system_key', 'expense_taxi')
        ->firstOrFail();

    $memberTaxi = Category::query()
        ->where('user_id', $member->id)
        ->where('system_key', 'expense_taxi')
        ->firstOrFail();

    $ownerChildTaxi = Category::factory()->create([
        'user_id' => $owner->id,
        'parent_id' => $ownerTaxi->id,
        'name' => 'Bolt Comfort',
        'type' => 'expense',
    ]);

    $ownerCafe = Category::query()
        ->where('user_id', $owner->id)
        ->where('system_key', 'expense_cafe')
        ->firstOrFail();

    // Transaction categorized with member's Taxi category
    Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $sharedAccount->id,
        'category_id' => $memberTaxi->id,
        'created_by' => $member->id,
        'type' => 'expense',
        'amount' => 180,
        'note' => 'Uklon поїздка',
        'happened_at' => now(),
    ]);

    // Transaction categorized with owner's subcategory of Taxi
    Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $sharedAccount->id,
        'category_id' => $ownerChildTaxi->id,
        'created_by' => $owner->id,
        'type' => 'expense',
        'amount' => 240,
        'note' => 'Bolt до вокзалу',
        'happened_at' => now(),
    ]);

    // Unrelated cafe expense
    Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $sharedAccount->id,
        'category_id' => $ownerCafe->id,
        'created_by' => $owner->id,
        'type' => 'expense',
        'amount' => 95,
        'note' => 'Капучино',
        'happened_at' => now(),
    ]);

    // Owner filters by their own Taxi category -> sees both member's Taxi and child subcategory
    $this->actingAs($owner);

    Livewire::test(ManageTransactions::class)
        ->filterTable('category_id', $ownerTaxi->id)
        ->assertSee('Uklon поїздка')
        ->assertSee('Bolt до вокзалу')
        ->assertDontSee('Капучино');

    // Member filters by their own Taxi category -> sees both too
    $this->actingAs($member);

    Livewire::test(ManageTransactions::class)
        ->filterTable('category_id', $memberTaxi->id)
        ->assertSee('Uklon поїздка')
        ->assertSee('Bolt до вокзалу')
        ->assertDontSee('Капучино');
});

test('transactions listing summary reflects active search and filters', function () {
    $user = User::factory()->create(['locale' => 'uk']);
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Mono',
        'currency' => 'UAH',
    ]);
    $cash = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Готівка',
        'currency' => 'UAH',
    ]);

    $taxiCategory = Category::query()
        ->where('user_id', $user->id)
        ->where('system_key', 'expense_taxi')
        ->firstOrFail();

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $taxiCategory->id,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 350,
        'note' => 'Uklon таксі',
        'happened_at' => now(),
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'created_by' => $user->id,
        'type' => 'income',
        'amount' => 1000,
        'note' => 'Фріланс',
        'happened_at' => now(),
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'transfer_destination_account_id' => $cash->id,
        'created_by' => $user->id,
        'type' => 'transfer',
        'amount' => 200,
        'note' => 'Переказ',
        'happened_at' => now(),
    ]);

    $this->actingAs($user);

    // Unfiltered: income +1000, expense -350, net +650, total 3, transfers 1
    $unfiltered = Livewire::test(ManageTransactions::class);
    $unfiltered
        ->assertSee('mur-tx-summary', false)
        ->assertSee('1 000.00')
        ->assertSee('350.00')
        ->assertSee('650.00');

    expect($unfiltered->instance()->getSummaryMetrics())
        ->toMatchArray([
            'total_count' => 3,
            'transfers_count' => 1,
            'net_positive' => true,
            'net_negative' => false,
        ]);

    // Filtered by Taxi category: income 0, expense 350, net -350, total 1, transfers 0
    $filtered = Livewire::test(ManageTransactions::class)
        ->filterTable('category_id', $taxiCategory->id);

    expect($filtered->instance()->getSummaryMetrics())
        ->toMatchArray([
            'total_count' => 1,
            'transfers_count' => 0,
            'net_positive' => false,
            'net_negative' => true,
        ])
        ->and($filtered->instance()->getSummaryMetrics()['expense_primary'])->toContain('350.00')
        ->and($filtered->instance()->getSummaryMetrics()['net_formatted'])->toContain('-350.00');
});

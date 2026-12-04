<?php

use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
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
        ->searchTable('атб')
        ->assertSee('АТБ продукти')
        ->assertDontSee('Невідома витрата')
        ->assertDontSee('Зарплата серпень')
        ->assertDontSee('Зняття готівки');

    Livewire::test(ManageTransactions::class)
        ->filterTable('type', 'income')
        ->assertSee('Зарплата серпень')
        ->assertDontSee('АТБ продукти')
        ->assertDontSee('Невідома витрата')
        ->assertDontSee('Зняття готівки');

    Livewire::test(ManageTransactions::class)
        ->filterTable('account_id', $cashAccount->id)
        ->assertSee('Невідома витрата')
        ->assertSee('Зняття готівки')
        ->assertDontSee('АТБ продукти')
        ->assertDontSee('Зарплата серпень');

    Livewire::test(ManageTransactions::class)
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

<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Accounts\Pages\ManageAccounts;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Resources\Transactions\Pages\CreateTransaction;
use App\Filament\Resources\Transactions\Pages\EditTransaction;
use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('guests are redirected to login from the root panel route', function () {
    $this->get('/')
        ->assertRedirect('/login');
});

test('authenticated user can open own budget resources', function () {
    $user = User::factory()->create();

    $account = Account::factory()->create([
        'user_id' => $user->id,
    ]);
    $category = Category::factory()->create([
        'user_id' => $user->id,
    ]);

    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $category->id,
        'created_by' => $user->id,
    ]);

    $this->actingAs($user);

    $this->get('/')->assertSuccessful();
    $this->get('/accounts')->assertSuccessful();
    $this->get('/categories')->assertSuccessful();
    $this->get('/transactions')->assertSuccessful();
    foreach ([
        'expense' => __('budget.transactions.add_expense'),
        'income' => __('budget.transactions.add_income'),
        'transfer' => __('budget.transactions.add_transfer'),
    ] as $type => $title) {
        $this->get("/transactions/create?type={$type}")
            ->assertSuccessful()
            ->assertSee($title);
    }
    $this->get("/transactions/{$transaction->getKey()}/edit")->assertSuccessful();
});

test('transaction timeline shows the transaction time', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Cash',
    ]);

    $happenedAt = now()->setTime(14, 30);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'created_by' => $user->id,
        'happened_at' => $happenedAt,
    ]);

    $this->actingAs($user)
        ->get('/transactions')
        ->assertSuccessful()
        ->assertSee($happenedAt->copy()->timezone($user->preferredTimezone())->format('H:i'));
});

test('authenticated user sees only own accounts categories and transactions', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $ownAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Мій рахунок',
    ]);
    $otherAccount = Account::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Чужий рахунок',
    ]);

    $ownCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Моя категорія',
    ]);
    $otherCategory = Category::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Чужа категорія',
    ]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $ownAccount->id,
        'category_id' => $ownCategory->id,
        'created_by' => $user->id,
        'note' => 'Моя транзакція',
        'happened_at' => now(),
    ]);

    Transaction::factory()->create([
        'user_id' => $otherUser->id,
        'account_id' => $otherAccount->id,
        'category_id' => $otherCategory->id,
        'created_by' => $otherUser->id,
        'note' => 'Чужа транзакція',
        'happened_at' => now(),
    ]);

    $this->actingAs($user)
        ->get('/accounts')
        ->assertSuccessful()
        ->assertSee('Мій рахунок')
        ->assertDontSee('Чужий рахунок');

    $categoryNames = CategoryResource::getEloquentQuery()->pluck('name')->all();

    expect($categoryNames)->toContain('Моя категорія')->not->toContain('Чужа категорія');

    $this->actingAs($user)
        ->get('/transactions')
        ->assertSuccessful()
        ->assertSee('Моя транзакція')
        ->assertDontSee('Чужа транзакція');
});

test('monobank transaction edit keeps only category and note mutable', function () {
    $user = User::factory()->create();

    $account = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Mono',
    ]);

    $destinationAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Інший рахунок',
    ]);

    $originalCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Стара категорія',
    ]);

    $newCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Нова категорія',
    ]);

    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $originalCategory->id,
        'created_by' => $user->id,
        'external_source' => 'monobank',
        'external_id' => 'mono-statement-1',
        'amount' => 100,
        'note' => 'Стара нотатка',
    ]);

    $page = new class extends EditTransaction
    {
        /** @param array<string, mixed> $data */
        public function exposeMutate(array $data): array
        {
            return $this->mutateFormDataBeforeSave($data);
        }
    };

    $page->record = $transaction;

    $data = $page->exposeMutate([
        'user_id' => $user->id,
        'account_id' => $destinationAccount->id,
        'category_id' => $newCategory->id,
        'amount' => 9999,
        'happened_at' => now()->subYear()->toDateString(),
        'note' => 'Нова нотатка',
    ]);

    expect($data['user_id'])->toBe($user->id)
        ->and($data['account_id'])->toBe($account->id)
        ->and($data['category_id'])->toBe($newCategory->id)
        ->and((float) $data['amount'])->toBe(100.0)
        ->and($data['note'])->toBe('Нова нотатка');
});

test('transactions on connected monobank accounts cannot be deleted', function () {
    $user = User::factory()->create();

    $monoAccount = Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-1',
        'sync_token' => 'token',
    ]);

    $cashAccount = Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => null,
    ]);

    $monoTransaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $monoAccount->id,
        'created_by' => $user->id,
    ]);

    $cashTransaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $cashAccount->id,
        'created_by' => $user->id,
    ]);

    expect(TransactionResource::canDelete($monoTransaction))->toBeFalse()
        ->and(TransactionResource::canDelete($cashTransaction))->toBeTrue();
});

test('account balances are recalculated after transaction changes for the same user', function () {
    $user = User::factory()->create();

    $sourceAccount = Account::factory()->create([
        'user_id' => $user->id,
        'opening_balance' => 1000,
        'balance' => 0,
    ]);

    $destinationAccount = Account::factory()->create([
        'user_id' => $user->id,
        'opening_balance' => 200,
        'balance' => 0,
    ]);

    $expense = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $sourceAccount->id,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 100,
    ]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $sourceAccount->id,
        'created_by' => $user->id,
        'type' => 'income',
        'amount' => 50,
    ]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $sourceAccount->id,
        'created_by' => $user->id,
        'transfer_destination_account_id' => $destinationAccount->id,
        'type' => 'transfer',
        'amount' => 25,
    ]);

    expect((float) $sourceAccount->fresh()->balance)->toBe(925.0)
        ->and((float) $destinationAccount->fresh()->balance)->toBe(225.0);

    $expense->delete();

    expect((float) $sourceAccount->fresh()->balance)->toBe(1025.0)
        ->and((float) $destinationAccount->fresh()->balance)->toBe(225.0);
});

test('create transaction page defaults to expense title and enforces transfer and ownership validation', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $ownAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Own EUR',
        'currency' => 'EUR',
    ]);
    $secondOwnAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Second EUR',
        'currency' => 'EUR',
    ]);
    $foreignAccount = Account::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Foreign Account',
    ]);
    $foreignCategory = Category::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Foreign Category',
    ]);

    $this->actingAs($user)
        ->get('/transactions/create')
        ->assertSuccessful()
        ->assertSee(__('budget.transactions.add_expense'));

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => 'transfer',
            'account_id' => $ownAccount->id,
            'transfer_destination_account_id' => null,
            'amount' => 50,
            'happened_at' => now()->toDateTimeString(),
        ])
        ->call('create')
        ->assertHasFormErrors(['transfer_destination_account_id' => 'required']);

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => 'transfer',
            'account_id' => $ownAccount->id,
            'transfer_destination_account_id' => $ownAccount->id,
            'amount' => 50,
            'happened_at' => now()->toDateTimeString(),
        ])
        ->call('create')
        ->assertHasFormErrors(['transfer_destination_account_id' => 'different']);

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => 'expense',
            'account_id' => $foreignAccount->id,
            'category_id' => $foreignCategory->id,
            'amount' => 50,
            'happened_at' => now()->toDateTimeString(),
        ])
        ->call('create')
        ->assertHasFormErrors(['account_id', 'category_id']);

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => 'transfer',
            'account_id' => $ownAccount->id,
            'transfer_destination_account_id' => $secondOwnAccount->id,
            'amount' => 75.5,
            'happened_at' => now()->toDateTimeString(),
            'note' => 'Own transfer',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = Transaction::query()->where('note', 'Own transfer')->firstOrFail();

    expect($created->user_id)->toBe($user->id)
        ->and($created->created_by)->toBe($user->id)
        ->and($created->transfer_destination_account_id)->toBe($secondOwnAccount->id);

    $this->actingAs($user)
        ->get('/transactions')
        ->assertSuccessful()
        ->assertSee('75.50 EUR');
});

test('creating accounts and categories assigns authenticated user ownership server-side', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test(ManageAccounts::class)
        ->callAction('create', [
            'name' => 'Euro Savings',
            'type' => 'savings',
            'currency' => 'eur',
            'opening_balance' => 300,
            'is_archived' => false,
        ])
        ->assertHasNoActionErrors();

    $account = Account::query()->where('name', 'Euro Savings')->firstOrFail();

    expect($account->user_id)->toBe($user->id)
        ->and($account->currency)->toBe('EUR');

    $this->actingAs($user)
        ->get('/accounts')
        ->assertSuccessful()
        ->assertSee('300.00 EUR');

    Livewire::test(ManageCategories::class)
        ->callAction('create', [
            'name' => 'Custom Books',
            'type' => 'expense',
            'color' => '#123456',
            'icon' => 'heroicon-o-book-open',
        ])
        ->assertHasNoActionErrors();

    $category = Category::query()->where('name', 'Custom Books')->firstOrFail();

    expect($category->user_id)->toBe($user->id);
});

test('user can quickly add expense and income via modal with smart default account selection', function () {
    $user = User::factory()->create();
    $cashAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Готівка',
        'currency' => 'UAH',
        'opening_balance' => 1000,
        'balance' => 1000,
    ]);
    $cardAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Картка',
        'currency' => 'UAH',
        'opening_balance' => 2000,
        'balance' => 2000,
    ]);

    $expenseCategory = Category::query()->where('user_id', $user->id)->where('type', 'expense')->firstOrFail();
    $incomeCategory = Category::query()->where('user_id', $user->id)->where('type', 'income')->firstOrFail();

    $this->actingAs($user);

    // Quick expense on Transactions page: default account (first active) is preselected automatically
    Livewire::test(ManageTransactions::class)
        ->callAction('createTransaction', [
            'amount' => 125.50,
            'category_id' => $expenseCategory->id,
            'note' => 'Кава',
        ])
        ->assertHasNoActionErrors();

    expect((float) $cashAccount->fresh()->balance)->toBe(874.5)
        ->and(TransactionResource::defaultAccountId())->toBe($cashAccount->id);

    // Quick income on Card switches last-used default account to Card
    Livewire::test(ManageTransactions::class)
        ->callAction('createTransaction', [
            'type' => 'income',
            'account_id' => $cardAccount->id,
            'amount' => 500,
            'category_id' => $incomeCategory->id,
            'note' => 'Бонус',
        ])
        ->assertHasNoActionErrors();

    expect((float) $cardAccount->fresh()->balance)->toBe(2500.0)
        ->and(TransactionResource::defaultAccountId())->toBe($cardAccount->id);

    // Quick expense from Dashboard automatically uses last-used account (Card)
    Livewire::test(Dashboard::class)
        ->callAction('createTransaction', [
            'amount' => 100,
            'note' => 'Таксі',
        ])
        ->assertHasNoActionErrors();

    expect((float) $cardAccount->fresh()->balance)->toBe(2400.0);
});

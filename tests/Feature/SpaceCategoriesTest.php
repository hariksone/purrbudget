<?php

use App\Filament\Widgets\AccountsBalanceOverview;
use App\Models\Account;
use App\Models\Category;
use App\Models\User;
use App\Services\Monobank\MonobankSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

use function Pest\Laravel\mock;

uses(RefreshDatabase::class);

test('creating a user seeds default categories only for that user', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    expect(Category::query()->where('user_id', $user->id)->count())->toBeGreaterThan(25)
        ->and(Category::query()->where('user_id', $user->id)->where('system_key', 'income_salary')->exists())->toBeTrue()
        ->and(Category::query()->where('user_id', $user->id)->where('system_key', 'expense_groceries')->exists())->toBeTrue()
        ->and(Category::query()->where('user_id', $otherUser->id)->where('system_key', 'income_salary')->exists())->toBeTrue();
});

test('monobank sync assigns categories and ownership to the account owner', function () {
    Http::fake([
        'https://api.monobank.ua/personal/client-info' => Http::response([
            'name' => 'Іван',
            'accounts' => [
                [
                    'id' => 'mono-1',
                    'sendId' => 'send-1',
                    'balance' => 100000,
                    'creditLimit' => 0,
                    'type' => 'black',
                    'currencyCode' => 980,
                    'cashbackType' => 'UAH',
                    'maskedPan' => ['537541******1234'],
                    'iban' => 'UA123',
                ],
            ],
        ]),
        'https://api.monobank.ua/personal/statement/mono-1/*' => Http::response([
            [
                'id' => 'st-1',
                'time' => 1_700_000_000,
                'amount' => -159900,
                'mcc' => 5411,
                'description' => 'Покупка в супермаркеті',
            ],
            [
                'id' => 'st-2',
                'time' => 1_700_000_100,
                'amount' => 12500,
                'mcc' => 0,
                'description' => 'Cashback mono',
            ],
        ]),
    ]);

    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $account = Account::query()->create([
        'user_id' => $user->id,
        'name' => 'Mono 5375',
        'type' => 'card',
        'currency' => 'UAH',
        'opening_balance' => 0,
        'balance' => 0,
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-1',
        'sync_token' => 'test-token',
        'sync_failed_at' => now()->subMinute(),
    ]);

    $importedCount = app(MonobankSyncService::class)->syncAccount($account, now()->subDays(5), $user->id);

    $expenseTransaction = $account->transactions()->where('external_id', 'st-1')->first();
    $incomeTransaction = $account->transactions()->where('external_id', 'st-2')->first();

    expect($importedCount)->toBe(2)
        ->and($expenseTransaction?->user_id)->toBe($user->id)
        ->and($incomeTransaction?->user_id)->toBe($user->id)
        ->and($expenseTransaction?->category?->system_key)->toBe('expense_groceries')
        ->and($incomeTransaction?->category?->system_key)->toBe('income_cashback')
        ->and($expenseTransaction?->category?->user_id)->toBe($user->id)
        ->and(Category::query()->where('user_id', $otherUser->id)->where('system_key', 'expense_groceries')->exists())->toBeTrue();

    $repeatedSyncCount = app(MonobankSyncService::class)->syncAccount($account, now()->subDays(5), $user->id);

    expect($repeatedSyncCount)->toBe(0)
        ->and($account->transactions()->count())->toBe(2)
        ->and($account->fresh()->last_synced_at)->not->toBeNull()
        ->and($account->fresh()->sync_failed_at)->toBeNull();
});

test('monobank sync records an API failure on the account', function () {
    Http::fake([
        'https://api.monobank.ua/personal/client-info' => Http::response([], 503),
    ]);

    $user = User::factory()->create();
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-unavailable-1',
        'sync_token' => 'unavailable-token',
    ]);

    expect(fn (): int => app(MonobankSyncService::class)->syncAccount($account, userId: $user->id))
        ->toThrow(RequestException::class);

    expect($account->fresh()->sync_failed_at)->not->toBeNull()
        ->and($account->fresh()->last_synced_at)->toBeNull();
});

test('monobank import keeps accounts separate for different users', function () {
    Http::fake([
        'https://api.monobank.ua/personal/client-info' => Http::response([
            'name' => 'Іван',
            'accounts' => [
                [
                    'id' => 'mono-credit-1',
                    'sendId' => 'send-credit-1',
                    'balance' => 150000,
                    'creditLimit' => 50000,
                    'type' => 'black',
                    'currencyCode' => 980,
                    'cashbackType' => 'UAH',
                    'maskedPan' => ['537541******1234'],
                    'iban' => 'UA123',
                ],
            ],
        ]),
        'https://api.monobank.ua/personal/statement/mono-credit-1/*' => Http::response([]),
    ]);

    $firstUser = User::factory()->create();
    $secondUser = User::factory()->create();

    $firstResult = app(MonobankSyncService::class)->importAccount(
        'test-token',
        'mono-credit-1',
        $firstUser->id,
    );

    $secondResult = app(MonobankSyncService::class)->importAccount(
        'test-token',
        'mono-credit-1',
        $secondUser->id,
    );

    expect((float) $firstResult['account']->opening_balance)->toBe(0.0)
        ->and((float) $firstResult['account']->balance)->toBe(1000.0)
        ->and((float) $firstResult['account']->credit_limit)->toBe(500.0)
        ->and($firstResult['account']->user_id)->toBe($firstUser->id)
        ->and($secondResult['account']->user_id)->toBe($secondUser->id)
        ->and(Account::query()->where('external_account_id', 'mono-credit-1')->count())->toBe(2);
});

test('account balance widget syncs only the current users monobank account', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $monobankAccount = Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-1',
        'sync_token' => 'test-token',
    ]);
    $otherUsersMonobankAccount = Account::factory()->create([
        'user_id' => $otherUser->id,
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-2',
        'sync_token' => 'test-token',
    ]);

    mock(MonobankSyncService::class)
        ->shouldReceive('syncAccount')
        ->once()
        ->withArgs(fn (Account $account, mixed $importFrom, int $userId): bool => $account->is($monobankAccount) && $importFrom === null && $userId === $user->id)
        ->andReturn(0);

    $this->actingAs($user);

    Livewire::test(AccountsBalanceOverview::class)
        ->call('syncMonobankAccount', $monobankAccount->getKey())
        ->assertNotified();

    Livewire::test(AccountsBalanceOverview::class)
        ->call('syncMonobankAccount', $otherUsersMonobankAccount->getKey());
});

test('account balance widget shows Monobank synchronization status', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'last_synced_at' => '2026-08-12 14:30:00',
        'sync_failed_at' => '2026-08-12 14:35:00',
    ]);

    $this->actingAs($user);

    Livewire::test(AccountsBalanceOverview::class)
        ->assertSee(__('budget.accounts.last_synced_at', ['time' => '12.08.2026 17:30']))
        ->assertSee(__('budget.accounts.sync_api_unavailable'))
        ->assertSeeHtml('aria-label="'.__('budget.accounts.sync_action').'"');
});

test('system category display name is translated by locale', function () {
    $user = User::factory()->create();

    $category = Category::query()
        ->where('user_id', $user->id)
        ->where('system_key', 'income_salary')
        ->firstOrFail();

    app()->setLocale('en');
    expect($category->display_name)->toBe('Salary');

    app()->setLocale('uk');
    expect($category->display_name)->toBe('Зарплата');
});

test('repeated monobank sync preserves user edited category note and account name', function () {
    Http::fake([
        'https://api.monobank.ua/personal/client-info' => Http::response([
            'name' => 'Іван',
            'accounts' => [
                [
                    'id' => 'mono-preserve-1',
                    'sendId' => 'send-preserve-1',
                    'balance' => 250000,
                    'creditLimit' => 0,
                    'type' => 'black',
                    'currencyCode' => 980,
                    'cashbackType' => 'UAH',
                    'maskedPan' => ['537541******9999'],
                    'iban' => 'UA999',
                ],
            ],
        ]),
        'https://api.monobank.ua/personal/statement/mono-preserve-1/*' => Http::response([
            [
                'id' => 'st-preserve-1',
                'time' => 1_700_000_000,
                'amount' => -50000,
                'mcc' => 5411,
                'description' => 'Супермаркет',
            ],
        ]),
    ]);

    $user = User::factory()->create();
    $customCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Особиста категорія',
        'type' => 'expense',
    ]);

    $account = Account::query()->create([
        'user_id' => $user->id,
        'name' => 'Моя чорна картка',
        'type' => 'card',
        'currency' => 'UAH',
        'opening_balance' => 0,
        'balance' => 0,
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-preserve-1',
        'sync_token' => 'preserve-token',
    ]);

    $syncService = app(MonobankSyncService::class);
    $syncService->syncAccount($account, now()->subDays(5), $user->id);

    $transaction = $account->transactions()->where('external_id', 'st-preserve-1')->firstOrFail();
    $transaction->update([
        'category_id' => $customCategory->id,
        'note' => 'Купив продукти на тиждень',
    ]);

    $syncService->syncAccount($account->fresh(), now()->subDays(5), $user->id);

    $transaction->refresh();
    $account->refresh();

    expect($account->name)->toBe('Моя чорна картка')
        ->and((float) $account->balance)->toBe(2500.0)
        ->and($transaction->category_id)->toBe($customCategory->id)
        ->and($transaction->note)->toBe('Купив продукти на тиждень')
        ->and($account->toArray())->not->toHaveKey('sync_token');
});

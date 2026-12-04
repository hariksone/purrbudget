<?php

use App\Filament\Resources\CategoryRules\Pages\ManageCategoryRules;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Monobank\MonobankSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('user can manage own category rules with validation and data isolation', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $ownCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Food Delivery',
        'type' => 'expense',
    ]);
    $foreignCategory = Category::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Foreign Category',
        'type' => 'expense',
    ]);

    $otherUsersRule = CategoryRule::factory()->create([
        'user_id' => $otherUser->id,
        'category_id' => $foreignCategory->id,
        'match_text' => 'Secret Merchant',
    ]);

    $this->actingAs($user)
        ->get('/category-rules')
        ->assertSuccessful()
        ->assertDontSee('Secret Merchant');

    Livewire::test(ManageCategoryRules::class)
        ->callAction('create', [
            'category_id' => $ownCategory->id,
            'transaction_type' => 'expense',
            'match_text' => null,
            'mcc' => null,
            'priority' => 20,
            'is_active' => true,
        ])
        ->assertHasActionErrors(['match_text', 'mcc']);

    Livewire::test(ManageCategoryRules::class)
        ->callAction('create', [
            'category_id' => $foreignCategory->id,
            'transaction_type' => 'expense',
            'match_text' => 'Glovo',
            'mcc' => null,
            'priority' => 20,
            'is_active' => true,
        ])
        ->assertHasActionErrors(['category_id']);

    Livewire::test(ManageCategoryRules::class)
        ->callAction('create', [
            'category_id' => $ownCategory->id,
            'transaction_type' => 'expense',
            'match_text' => 'Glovo, Bolt Food',
            'mcc' => null,
            'priority' => 50,
            'is_active' => true,
        ])
        ->assertHasNoActionErrors();

    $rule = CategoryRule::query()->where('match_text', 'Glovo, Bolt Food')->firstOrFail();

    expect($rule->user_id)->toBe($user->id)
        ->and($rule->category_id)->toBe($ownCategory->id)
        ->and($rule->priority)->toBe(50);

    Livewire::test(ManageCategoryRules::class)
        ->assertCanSeeTableRecords([$rule])
        ->assertCanNotSeeTableRecords([$otherUsersRule]);
});

test('custom user category rules override default monobank categorization by priority', function () {
    Http::fake([
        'https://api.monobank.ua/personal/client-info' => Http::response([
            'name' => 'Іван',
            'accounts' => [
                [
                    'id' => 'mono-rules-1',
                    'balance' => 100000,
                    'creditLimit' => 0,
                    'type' => 'black',
                    'currencyCode' => 980,
                    'maskedPan' => ['537541******7777'],
                ],
            ],
        ]),
        'https://api.monobank.ua/personal/statement/mono-rules-1/*' => Http::response([
            [
                'id' => 'rule-st-1',
                'time' => 1_700_020_000,
                'amount' => -45000,
                'mcc' => 5411,
                'description' => 'Glovo Market Kyiv',
            ],
            [
                'id' => 'rule-st-2',
                'time' => 1_700_020_100,
                'amount' => -12000,
                'mcc' => 5411,
                'description' => 'АТБ-Маркет',
            ],
        ]),
    ]);

    $user = User::factory()->create();
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-rules-1',
        'sync_token' => 'rules-token',
    ]);

    $deliveryCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Доставка їжі',
        'type' => 'expense',
    ]);
    $lowPriorityCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Загальний маркет',
        'type' => 'expense',
    ]);

    CategoryRule::factory()->create([
        'user_id' => $user->id,
        'category_id' => $lowPriorityCategory->id,
        'transaction_type' => 'expense',
        'match_text' => 'market',
        'mcc' => 5411,
        'priority' => 10,
        'is_active' => true,
    ]);

    CategoryRule::factory()->create([
        'user_id' => $user->id,
        'category_id' => $deliveryCategory->id,
        'transaction_type' => 'expense',
        'match_text' => 'glovo',
        'mcc' => 5411,
        'priority' => 100,
        'is_active' => true,
    ]);

    // Inactive rule should be ignored
    CategoryRule::factory()->create([
        'user_id' => $user->id,
        'category_id' => $deliveryCategory->id,
        'transaction_type' => 'expense',
        'match_text' => 'атб',
        'priority' => 200,
        'is_active' => false,
    ]);

    app(MonobankSyncService::class)->syncAccount($account, now()->subDays(5), $user->id);

    $glovoTransaction = Transaction::query()->where('external_id', 'rule-st-1')->firstOrFail();
    $atbTransaction = Transaction::query()->where('external_id', 'rule-st-2')->firstOrFail();

    expect($glovoTransaction->category_id)->toBe($deliveryCategory->id)
        ->and($atbTransaction->category?->system_key)->toBe('expense_groceries');
});

test('category rules can be applied retroactively from ManageCategoryRules with uncategorized option', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $account = Account::factory()->create(['user_id' => $user->id]);
    $secondAccount = Account::factory()->create(['user_id' => $user->id]);
    $otherAccount = Account::factory()->create(['user_id' => $otherUser->id]);

    $oldCategory = Category::factory()->create(['user_id' => $user->id, 'name' => 'Other']);
    $coffeeCategory = Category::factory()->create(['user_id' => $user->id, 'name' => 'Coffee Shops']);

    $rule = CategoryRule::factory()->create([
        'user_id' => $user->id,
        'category_id' => $coffeeCategory->id,
        'transaction_type' => 'expense',
        'match_text' => 'starbucks, aroma kava',
        'priority' => 50,
        'is_active' => true,
    ]);

    $uncategorizedMatch = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => null,
        'type' => 'expense',
        'note' => 'Aroma Kava latte',
    ]);
    $categorizedMatch = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $oldCategory->id,
        'type' => 'expense',
        'note' => 'Starbucks Airport',
    ]);
    $transferWithMatchingNote = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'transfer_destination_account_id' => $secondAccount->id,
        'category_id' => null,
        'type' => 'transfer',
        'note' => 'Starbucks refund transfer',
    ]);
    $otherUsersTransaction = Transaction::factory()->create([
        'user_id' => $otherUser->id,
        'account_id' => $otherAccount->id,
        'category_id' => null,
        'type' => 'expense',
        'note' => 'Starbucks foreign',
    ]);

    $this->actingAs($user);

    Livewire::test(ManageCategoryRules::class)
        ->callAction('applyAllRules', [
            'only_uncategorized' => true,
        ])
        ->assertNotified();

    expect($uncategorizedMatch->fresh()->category_id)->toBe($coffeeCategory->id)
        ->and($categorizedMatch->fresh()->category_id)->toBe($oldCategory->id)
        ->and($transferWithMatchingNote->fresh()->category_id)->toBeNull()
        ->and($otherUsersTransaction->fresh()->category_id)->toBeNull();

    Livewire::test(ManageCategoryRules::class)
        ->callTableAction('applyRule', $rule, [
            'only_uncategorized' => false,
        ])
        ->assertNotified();

    expect($categorizedMatch->fresh()->category_id)->toBe($coffeeCategory->id)
        ->and($transferWithMatchingNote->fresh()->category_id)->toBeNull()
        ->and($otherUsersTransaction->fresh()->category_id)->toBeNull();
});

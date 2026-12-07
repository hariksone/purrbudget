<?php

use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Categories\CategoryRuleMatcher;
use App\Services\Family\FamilyService;
use App\Services\Reports\NotificationDispatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('cancelled monobank hold and matching refund are both auto-excluded from analytics live and in cleanup', function () {
    $user = User::factory()->create();
    $webhookToken = $user->ensureMonobankWebhookToken();

    $card = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-hold-1',
        'sync_token' => 'token-hold',
    ]);

    $holdTime = now()->subDay()->timestamp;
    $cancelTime = now()->timestamp;

    // 1. Live webhook: Glovo hold (-827.28) then Скасування. Glovo (+827.28)
    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-hold-1',
            'statementItem' => [
                'id' => 'hold-glovo-1',
                'time' => $holdTime,
                'description' => 'Glovo',
                'mcc' => 5811,
                'hold' => true,
                'amount' => -82728,
                'balance' => 1000000,
            ],
        ],
    ])->assertOk();

    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-hold-1',
            'statementItem' => [
                'id' => 'cancel-glovo-1',
                'time' => $cancelTime,
                'description' => 'Скасування. Glovo',
                'mcc' => 5811,
                'hold' => false,
                'amount' => 82728,
                'balance' => 1082728,
            ],
        ],
    ])->assertOk();

    expect(Transaction::query()->where('external_id', 'hold-glovo-1')->firstOrFail()->exclude_from_analytics)->toBeTrue()
        ->and(Transaction::query()->where('external_id', 'cancel-glovo-1')->firstOrFail()->exclude_from_analytics)->toBeTrue();

    // 2. Retrospective cleanup: legacy Uklon hold (-150) + Скасування. Uklon (+150), plus different-amount real Uklon (-200)
    $uklonHold = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $card->id,
        'type' => 'expense',
        'external_source' => 'monobank',
        'external_id' => 'legacy-uklon-hold',
        'amount' => 150,
        'note' => 'Uklon',
        'external_payload' => ['description' => 'Uklon', 'hold' => true, 'mcc' => 4121],
        'happened_at' => now()->subDays(3),
    ]);
    $uklonCancel = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $card->id,
        'type' => 'income',
        'external_source' => 'monobank',
        'external_id' => 'legacy-uklon-cancel',
        'amount' => 150,
        'note' => 'Скасування. Uklon',
        'external_payload' => ['description' => 'Скасування. Uklon', 'hold' => false, 'mcc' => 4121],
        'happened_at' => now()->subDays(2),
    ]);
    $realUklon = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $card->id,
        'type' => 'expense',
        'external_source' => 'monobank',
        'external_id' => 'legacy-uklon-real',
        'amount' => 200,
        'note' => 'Uklon',
        'external_payload' => ['description' => 'Uklon', 'hold' => false, 'mcc' => 4121],
        'happened_at' => now()->subDays(2),
    ]);

    $this->artisan('monobank:cleanup-transactions')->assertSuccessful();

    expect($uklonHold->fresh()->exclude_from_analytics)->toBeTrue()
        ->and($uklonCancel->fresh()->exclude_from_analytics)->toBeTrue()
        ->and($realUklon->fresh()->exclude_from_analytics)->toBeFalse();
});

test('family category rules match partner shared card transactions and map to owner equivalent category', function () {
    $owner = User::factory()->create(['name' => 'Igor']);
    $partner = User::factory()->create(['name' => 'Anna']);

    $familyService = app(FamilyService::class);
    $family = $familyService->createFamily($owner, 'Мяу');
    $invite = $familyService->createInvitation($family, $owner, 'editor');
    $familyService->acceptInvitation($invite, $partner);

    $partnerCard = Account::factory()->create([
        'user_id' => $partner->id,
        'family_id' => $family->id,
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-partner-rule',
        'sync_token' => 'token-partner',
    ]);

    $ownerHome = Category::query()->where('user_id', $owner->id)->where('system_key', 'expense_home')->firstOrFail();
    $partnerHome = Category::query()->where('user_id', $partner->id)->where('system_key', 'expense_home')->firstOrFail();

    // Owner creates a rule for "Rozetka" -> owner's Home category
    $rule = CategoryRule::factory()->create([
        'user_id' => $owner->id,
        'category_id' => $ownerHome->id,
        'transaction_type' => 'expense',
        'match_text' => 'rozetka',
        'priority' => 100,
        'is_active' => true,
    ]);

    // Existing partner transaction on shared card gets categorized via owner's rule into PARTNER's Home category
    $existingTx = Transaction::factory()->create([
        'user_id' => $partner->id,
        'account_id' => $partnerCard->id,
        'category_id' => null,
        'type' => 'expense',
        'amount' => 580,
        'note' => 'Rozetka',
        'happened_at' => now()->subHour(),
    ]);

    $updated = app(CategoryRuleMatcher::class)->applyRulesToExistingTransactions($owner, $rule);

    expect($updated)->toBe(1)
        ->and($existingTx->fresh()->category_id)->toBe($partnerHome->id);

    // New webhook transaction on partner's card also picks up owner's family rule and maps to partner's category
    $partnerWebhookToken = $partner->ensureMonobankWebhookToken();

    $this->postJson(route('webhooks.monobank', ['token' => $partnerWebhookToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-partner-rule',
            'statementItem' => [
                'id' => 'partner-rozetka-new',
                'time' => now()->timestamp,
                'description' => 'Rozetka.ua',
                'mcc' => 5262,
                'amount' => -45000,
                'balance' => 500000,
            ],
        ],
    ])->assertOk();

    $webhookTx = Transaction::query()->where('external_id', 'partner-rozetka-new')->firstOrFail();
    expect($webhookTx->category_id)->toBe($partnerHome->id);
});

test('budget progress counts subcategories and partner same-name custom categories', function () {
    $owner = User::factory()->create();
    $partner = User::factory()->create();

    $familyService = app(FamilyService::class);
    $family = $familyService->createFamily($owner, 'Мяу');
    $invite = $familyService->createInvitation($family, $owner, 'editor');
    $familyService->acceptInvitation($invite, $partner);

    $ownerAccount = Account::factory()->create([
        'user_id' => $owner->id,
        'family_id' => $family->id,
        'currency' => 'UAH',
    ]);
    $partnerAccount = Account::factory()->create([
        'user_id' => $partner->id,
        'family_id' => $family->id,
        'currency' => 'UAH',
    ]);

    $ownerParent = Category::factory()->create([
        'user_id' => $owner->id,
        'name' => 'Доставка їжі',
        'type' => 'expense',
    ]);
    $ownerChild = Category::factory()->create([
        'user_id' => $owner->id,
        'parent_id' => $ownerParent->id,
        'name' => 'Піца',
        'type' => 'expense',
    ]);
    $partnerSameName = Category::factory()->create([
        'user_id' => $partner->id,
        'name' => 'доставка їжі',
        'type' => 'expense',
    ]);

    Budget::factory()->create([
        'user_id' => $owner->id,
        'family_id' => $family->id,
        'category_id' => $ownerParent->id,
        'amount' => 1000,
        'currency' => 'UAH',
        'is_active' => true,
    ]);

    Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $ownerAccount->id,
        'category_id' => $ownerChild->id,
        'type' => 'expense',
        'amount' => 450,
        'happened_at' => now(),
    ]);
    Transaction::factory()->create([
        'user_id' => $partner->id,
        'account_id' => $partnerAccount->id,
        'category_id' => $partnerSameName->id,
        'type' => 'expense',
        'amount' => 400,
        'happened_at' => now(),
    ]);

    $progress = app(BudgetProgressService::class)->progressForUser($owner);

    expect($progress)->toHaveCount(1)
        ->and($progress[0]['spent'])->toBe(850.0)
        ->and($progress[0]['status'])->toBe('warning');
});

test('shared family budget alert notifies all family members in their preferred locale', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $owner = User::factory()->create([
        'locale' => 'uk',
        'telegram_id' => '10001',
        'telegram_chat_id' => '10001',
        'notify_budget_alerts' => true,
    ]);
    $partner = User::factory()->create([
        'locale' => 'en',
        'telegram_id' => '10002',
        'telegram_chat_id' => '10002',
        'notify_budget_alerts' => true,
    ]);

    $familyService = app(FamilyService::class);
    $family = $familyService->createFamily($owner, 'Мяу');
    $invite = $familyService->createInvitation($family, $owner, 'editor');
    $familyService->acceptInvitation($invite, $partner);

    $partnerSharedCard = Account::factory()->create([
        'user_id' => $partner->id,
        'family_id' => $family->id,
        'currency' => 'UAH',
    ]);

    $ownerTaxi = Category::query()->where('user_id', $owner->id)->where('system_key', 'expense_taxi')->firstOrFail();
    $partnerTaxi = Category::query()->where('user_id', $partner->id)->where('system_key', 'expense_taxi')->firstOrFail();

    Budget::factory()->create([
        'user_id' => $owner->id,
        'family_id' => $family->id,
        'category_id' => $ownerTaxi->id,
        'amount' => 500,
        'currency' => 'UAH',
        'is_active' => true,
    ]);

    $tx = Transaction::factory()->create([
        'user_id' => $partner->id,
        'account_id' => $partnerSharedCard->id,
        'category_id' => $partnerTaxi->id,
        'type' => 'expense',
        'amount' => 600,
        'happened_at' => now(),
    ]);

    app(NotificationDispatchService::class)->notifyBudgetAlertForTransaction($tx);

    Http::assertSentCount(2);
    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '10001'
        && str_contains((string) $request['text'], 'Перевищено бюджет')
        && str_contains((string) $request['text'], '120%'));
    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '10002'
        && str_contains((string) $request['text'], 'exceeded')
        && str_contains((string) $request['text'], '120%'));
});

test('quickCategory normalizes partner category ownership and csv export respects analytics filter', function () {
    $owner = User::factory()->create();
    $partner = User::factory()->create();

    $familyService = app(FamilyService::class);
    $family = $familyService->createFamily($owner, 'Мяу');
    $invite = $familyService->createInvitation($family, $owner, 'editor');
    $familyService->acceptInvitation($invite, $partner);

    $partnerSharedAccount = Account::factory()->create([
        'user_id' => $partner->id,
        'family_id' => $family->id,
        'currency' => 'UAH',
    ]);

    $ownerCafe = Category::query()->where('user_id', $owner->id)->where('system_key', 'expense_cafe')->firstOrFail();
    $partnerCafe = Category::query()->where('user_id', $partner->id)->where('system_key', 'expense_cafe')->firstOrFail();

    $includedTx = Transaction::factory()->create([
        'user_id' => $partner->id,
        'account_id' => $partnerSharedAccount->id,
        'category_id' => null,
        'type' => 'expense',
        'amount' => 180,
        'note' => 'Included coffee',
        'exclude_from_analytics' => false,
        'happened_at' => now(),
    ]);
    Transaction::factory()->create([
        'user_id' => $partner->id,
        'account_id' => $partnerSharedAccount->id,
        'category_id' => null,
        'type' => 'expense',
        'amount' => 999,
        'note' => 'Excluded technical entry',
        'exclude_from_analytics' => true,
        'happened_at' => now(),
    ]);

    $this->actingAs($owner);

    // Owner picks THEIR OWN Cafe category on Partner's transaction -> stored as Partner's Cafe category!
    Livewire::test(ManageTransactions::class)
        ->callTableAction('quickCategory', $includedTx, data: [
            'category_id' => $ownerCafe->id,
        ])
        ->assertNotified();

    expect($includedTx->fresh()->category_id)->toBe($partnerCafe->id);

    // CSV export respects analytics=included and analytics=excluded
    $includedCsv = $this->get(route('exports.transactions.csv', ['analytics' => 'included']))->streamedContent();
    expect($includedCsv)
        ->toContain('Included coffee')
        ->not->toContain('Excluded technical entry');

    $excludedCsv = $this->get(route('exports.transactions.csv', ['analytics' => 'excluded']))->streamedContent();
    expect($excludedCsv)
        ->toContain('Excluded technical entry')
        ->not->toContain('Included coffee');
});

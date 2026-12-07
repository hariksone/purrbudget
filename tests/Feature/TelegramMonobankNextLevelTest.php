<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Family\FamilyService;
use App\Services\Monobank\MonobankSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('monobank webhook sends instant telegram push when enabled and supports inline recategorization', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
        'services.telegram.webhook_secret' => 'valid-secret',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
    ]);

    $user = User::factory()->create([
        'locale' => 'uk',
        'telegram_id' => '717171',
        'telegram_chat_id' => '717171',
        'notify_monobank_transactions' => true,
        'notify_budget_alerts' => false,
    ]);
    $otherUser = User::factory()->create([
        'locale' => 'uk',
        'telegram_id' => '818181',
        'telegram_chat_id' => '818181',
    ]);

    $webhookToken = $user->ensureMonobankWebhookToken();

    $card = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Mono Black',
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-push-1',
        'sync_token' => 'mono-token-push',
        'credit_limit' => 10000,
        'balance' => 5000,
    ]);

    $targetCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Обіди в офісі',
        'type' => 'expense',
    ]);

    $payload = [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-push-1',
            'statementItem' => [
                'id' => 'mono-push-tx-1',
                'time' => now()->timestamp,
                'description' => 'Specialty Coffee Bar',
                'mcc' => 5814,
                'amount' => -15000,
                'balance' => 1485000,
            ],
        ],
    ];

    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), $payload)
        ->assertOk();

    // Duplicate delivery does not send a second push
    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), $payload)
        ->assertOk();

    $transaction = Transaction::query()->where('external_id', 'mono-push-tx-1')->firstOrFail();

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && $request['chat_id'] === '717171'
        && str_contains((string) $request['text'], 'Specialty Coffee Bar')
        && str_contains((string) $request['text'], '4 850.00')
        && ($request['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null) === "tx:cat:{$transaction->id}:0");

    // Unauthorized user cannot change category via callback
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'callback_query' => [
                'id' => 'cb-unauth',
                'from' => ['id' => 818181],
                'message' => ['chat' => ['id' => 818181], 'message_id' => 50],
                'data' => "tx:setcat:{$transaction->id}:{$targetCategory->id}",
            ],
        ])
        ->assertOk();

    expect($transaction->fresh()->category_id)->not->toBe($targetCategory->id);

    // Owner opens category picker -> message is edited with category buttons
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'callback_query' => [
                'id' => 'cb-open-picker',
                'from' => ['id' => 717171],
                'message' => ['chat' => ['id' => 717171], 'message_id' => 99],
                'data' => "tx:cat:{$transaction->id}:0",
            ],
        ])
        ->assertOk();

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/editMessageText')
        && ($request['message_id'] ?? null) === 99
        && str_contains((string) $request['text'], __('budget.telegram.choose_category_prompt', locale: 'uk')));

    // Owner selects target category -> transaction is updated and message is edited in place
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'callback_query' => [
                'id' => 'cb-set-cat',
                'from' => ['id' => 717171],
                'message' => ['chat' => ['id' => 717171], 'message_id' => 99],
                'data' => "tx:setcat:{$transaction->id}:{$targetCategory->id}",
            ],
        ])
        ->assertOk();

    expect($transaction->fresh()->category_id)->toBe($targetCategory->id);

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/editMessageText')
        && ($request['message_id'] ?? null) === 99
        && str_contains((string) $request['text'], 'Обіди в офісі')
        && ($request['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null) === "tx:cat:{$transaction->id}:0");
});

test('telegram bot /last command lists recent personal and shared family transactions in user timezone', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
        'services.telegram.webhook_secret' => 'valid-secret',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $owner = User::factory()->create([
        'name' => 'Олег',
        'locale' => 'uk',
        'timezone' => 'Europe/Kyiv',
        'telegram_id' => '313131',
        'telegram_chat_id' => '313131',
    ]);
    $partner = User::factory()->create(['name' => 'Анна']);

    $familyService = app(FamilyService::class);
    $family = $familyService->createFamily($owner, 'Сімʼя');
    $invite = $familyService->createInvitation($family, $owner, 'editor');
    $familyService->acceptInvitation($invite, $partner);

    $ownAccount = Account::factory()->create([
        'user_id' => $owner->id,
        'name' => 'Готівка',
        'currency' => 'UAH',
    ]);
    $sharedAccount = Account::factory()->create([
        'user_id' => $partner->id,
        'family_id' => $family->id,
        'name' => 'Спільна картка',
        'currency' => 'UAH',
    ]);

    $category = Category::factory()->create([
        'user_id' => $owner->id,
        'name' => 'Продукти',
        'type' => 'expense',
    ]);

    Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $ownAccount->id,
        'category_id' => $category->id,
        'type' => 'expense',
        'amount' => 240,
        'note' => 'Сільпо',
        'happened_at' => '2026-12-07 09:00:00',
    ]);
    Transaction::factory()->create([
        'user_id' => $partner->id,
        'account_id' => $sharedAccount->id,
        'type' => 'income',
        'amount' => 1500,
        'note' => 'Кешбек',
        'happened_at' => '2026-12-07 09:30:00',
    ]);

    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 313131],
                'from' => ['id' => 313131],
                'text' => '/last 5',
            ],
        ])
        ->assertOk();

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && str_contains((string) $request['text'], 'Останні транзакції')
        && str_contains((string) $request['text'], 'Сільпо')
        && str_contains((string) $request['text'], '11:00')
        && str_contains((string) $request['text'], 'Кешбек')
        && str_contains((string) $request['text'], 'Спільна картка'));
});

test('telegram bot supports @account tag, transfers between accounts, and savings goal top-up', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
        'services.telegram.webhook_secret' => 'valid-secret',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $user = User::factory()->create([
        'locale' => 'uk',
        'telegram_id' => '919191',
        'telegram_chat_id' => '919191',
    ]);

    $monoCard = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Mono Black',
        'type' => 'card',
        'currency' => 'UAH',
        'opening_balance' => 3000,
        'balance' => 3000,
    ]);
    $cashAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Готівка',
        'type' => 'cash',
        'currency' => 'UAH',
        'opening_balance' => 1000,
        'balance' => 1000,
    ]);
    $user->update(['telegram_default_account_id' => $monoCard->id]);

    $vacationGoal = SavingsGoal::factory()->create([
        'user_id' => $user->id,
        'name' => 'Відпустка',
        'currency' => 'UAH',
        'target_amount' => 5000,
        'current_amount' => 1000,
        'is_completed' => false,
    ]);
    SavingsGoal::factory()->create([
        'user_id' => $user->id,
        'name' => 'Банка на авто',
        'currency' => 'UAH',
        'target_amount' => 10000,
        'current_amount' => 2000,
        'external_source' => 'monobank_jar',
        'external_id' => 'jar-readonly-1',
    ]);

    // 1. Quick expense with @account selector overrides default account
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 919191],
                'from' => ['id' => 919191],
                'text' => '150 кава @готівка',
            ],
        ])
        ->assertOk();

    $cashTx = Transaction::query()->where('account_id', $cashAccount->id)->where('type', 'expense')->firstOrFail();
    expect((float) $cashTx->amount)->toBe(150.0)
        ->and($cashTx->note)->toBe('кава')
        ->and((float) $cashAccount->fresh()->balance)->toBe(850.0)
        ->and((float) $monoCard->fresh()->balance)->toBe(3000.0);

    // 2. Unknown @account does not create a transaction and shows available accounts
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 919191],
                'from' => ['id' => 919191],
                'text' => '99 снек @невідомий',
            ],
        ])
        ->assertOk();

    expect(Transaction::query()->count())->toBe(1);
    Http::assertSent(fn (HttpRequest $request): bool => str_contains((string) $request['text'], 'невідомий')
        && str_contains((string) $request['text'], 'Готівка'));

    // 3. Transfer between accounts
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 919191],
                'from' => ['id' => 919191],
                'text' => 'переказ 500 @mono -> @готівка на продукти',
            ],
        ])
        ->assertOk();

    $transfer = Transaction::query()->where('type', 'transfer')->firstOrFail();
    expect((int) $transfer->account_id)->toBe($monoCard->id)
        ->and((int) $transfer->transfer_destination_account_id)->toBe($cashAccount->id)
        ->and((float) $transfer->amount)->toBe(500.0)
        ->and($transfer->note)->toBe('на продукти')
        ->and((float) $monoCard->fresh()->balance)->toBe(2500.0)
        ->and((float) $cashAccount->fresh()->balance)->toBe(1350.0);

    // 4. Savings goal top-up with source account deduction
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 919191],
                'from' => ['id' => 919191],
                'text' => 'ціль +400 відпустка @готівка',
            ],
        ])
        ->assertOk();

    expect((float) $vacationGoal->fresh()->current_amount)->toBe(1400.0)
        ->and((float) $cashAccount->fresh()->balance)->toBe(950.0);

    // 5. Monobank jar rejects manual top-up
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 919191],
                'from' => ['id' => 919191],
                'text' => 'ціль 300 Банка на авто',
            ],
        ])
        ->assertOk();

    Http::assertSent(fn (HttpRequest $request): bool => str_contains((string) $request['text'], 'синхронізується автоматично'));
});

test('monobank dispatch command syncs monobank jars in background while respecting per-token rate limit', function () {
    Http::fake([
        'https://api.monobank.ua/personal/client-info' => Http::response([
            'accounts' => [],
            'jars' => [
                [
                    'id' => 'jar-1',
                    'title' => 'Подорож',
                    'currencyCode' => 980,
                    'balance' => 350000,
                    'goal' => 500000,
                ],
                [
                    'id' => 'jar-2',
                    'title' => 'Ноутбук',
                    'currencyCode' => 980,
                    'balance' => 200000,
                    'goal' => 200000,
                ],
            ],
        ]),
    ]);

    $user = User::factory()->create();

    $jarOne = SavingsGoal::factory()->create([
        'user_id' => $user->id,
        'name' => 'Подорож',
        'currency' => 'UAH',
        'target_amount' => 5000,
        'current_amount' => 1000,
        'external_source' => 'monobank_jar',
        'external_id' => 'jar-1',
        'sync_token' => 'token-jars-a',
        'last_synced_at' => now()->subMinutes(15),
    ]);
    $jarTwo = SavingsGoal::factory()->create([
        'user_id' => $user->id,
        'name' => 'Ноутбук',
        'currency' => 'UAH',
        'target_amount' => 2000,
        'current_amount' => 500,
        'external_source' => 'monobank_jar',
        'external_id' => 'jar-2',
        'sync_token' => 'token-jars-a',
        'last_synced_at' => now()->subMinutes(10),
    ]);
    $recentJar = SavingsGoal::factory()->create([
        'user_id' => $user->id,
        'name' => 'Свіжа банка',
        'currency' => 'UAH',
        'target_amount' => 1000,
        'current_amount' => 100,
        'external_source' => 'monobank_jar',
        'external_id' => 'jar-recent',
        'sync_token' => 'token-jars-recent',
        'last_synced_at' => now()->subSeconds(20),
    ]);

    $this->artisan('monobank:dispatch-syncs')
        ->expectsOutput('Synced 0 Monobank account(s). Synced 2 Monobank jar(s). Jars skipped (rate-limit): 1.')
        ->assertSuccessful();

    // Only one client-info call was made for both jars sharing token-jars-a
    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->hasHeader('X-Token', 'token-jars-a'));

    expect((float) $jarOne->fresh()->current_amount)->toBe(3500.0)
        ->and($jarOne->fresh()->is_completed)->toBeFalse()
        ->and((float) $jarTwo->fresh()->current_amount)->toBe(2000.0)
        ->and($jarTwo->fresh()->is_completed)->toBeTrue()
        ->and((float) $recentJar->fresh()->current_amount)->toBe(100.0);
});

test('monobank transaction push notifies family members on shared cards and supports incremental sync fallback', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
        'https://api.monobank.ua/personal/client-info' => Http::response([
            'accounts' => [
                [
                    'id' => 'mono-shared-partner',
                    'currencyCode' => 980,
                    'balance' => 748700,
                    'creditLimit' => 0,
                    'maskedPan' => ['444111******4686'],
                ],
            ],
        ]),
        'https://api.monobank.ua/personal/statement/*' => Http::response([
            [
                'id' => 'sync-fallback-tx-1',
                'time' => now()->subMinutes(2)->timestamp,
                'description' => 'Сільпо',
                'mcc' => 5411,
                'amount' => -25000,
                'balance' => 723700,
            ],
        ]),
    ]);

    $owner = User::factory()->create([
        'name' => 'Igor',
        'locale' => 'uk',
        'telegram_id' => '55001',
        'telegram_chat_id' => '55001',
        'notify_monobank_transactions' => true,
        'notify_budget_alerts' => false,
    ]);
    $partner = User::factory()->create([
        'name' => 'Anna',
        'locale' => 'uk',
        'telegram_id' => '55002',
        'telegram_chat_id' => '55002',
        'notify_monobank_transactions' => false,
        'notify_budget_alerts' => false,
    ]);

    $familyService = app(FamilyService::class);
    $family = $familyService->createFamily($owner, 'Мяу');
    $invite = $familyService->createInvitation($family, $owner, 'editor');
    $familyService->acceptInvitation($invite, $partner);

    $partnerWebhookToken = $partner->ensureMonobankWebhookToken();

    $partnerCard = Account::factory()->create([
        'user_id' => $partner->id,
        'family_id' => $family->id,
        'name' => 'Mono Anna',
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-shared-partner',
        'sync_token' => 'token-shared-partner',
        'last_synced_at' => now()->subMinutes(5),
    ]);

    // 1. Webhook on partner's shared card notifies Igor (who enabled pushes), not Anna (disabled)
    $this->postJson(route('webhooks.monobank', ['token' => $partnerWebhookToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-shared-partner',
            'statementItem' => [
                'id' => 'partner-uklon-1',
                'time' => now()->timestamp,
                'description' => 'Uklon',
                'mcc' => 4121,
                'amount' => -13400,
                'balance' => 748700,
            ],
        ],
    ])->assertOk();

    $uklonTx = Transaction::query()->where('external_id', 'partner-uklon-1')->firstOrFail();

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && $request['chat_id'] === '55001'
        && str_contains((string) $request['text'], 'Uklon')
        && str_contains((string) $request['text'], 'Anna')
        && ($request['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null) === "tx:cat:{$uklonTx->id}:0");

    Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && $request['chat_id'] === '55002');

    // 2. Incremental syncAccount() also sends push to Igor for fresh transactions
    app(MonobankSyncService::class)->syncAccount($partnerCard, userId: $partner->id);

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && $request['chat_id'] === '55001'
        && str_contains((string) $request['text'], 'Сільпо'));
});

<?php

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('monobank webhook endpoint verifies valid tokens on GET and rejects unknown tokens', function () {
    $user = User::factory()->create();
    $token = $user->ensureMonobankWebhookToken();

    $this->getJson(route('webhooks.monobank', ['token' => 'unknown-token']))
        ->assertNotFound();

    $this->postJson(route('webhooks.monobank', ['token' => 'unknown-token']), ['type' => 'StatementItem'])
        ->assertNotFound();

    $this->getJson(route('webhooks.monobank', ['token' => $token]))
        ->assertOk()
        ->assertJson(['status' => 'ok']);
});

test('monobank webhook imports card transaction, updates balance with credit limit, sends budget alert once, and pairs internal transfer', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $user = User::factory()->create([
        'locale' => 'uk',
        'telegram_id' => '515151',
        'telegram_chat_id' => '515151',
        'notify_budget_alerts' => true,
    ]);
    $webhookToken = $user->ensureMonobankWebhookToken();

    $blackCard = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Mono Black',
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-black-1',
        'sync_token' => 'mono-token-1',
        'credit_limit' => 10000,
        'balance' => 5000,
    ]);
    $whiteCard = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Mono White',
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-white-1',
        'sync_token' => 'mono-token-1',
        'credit_limit' => 0,
        'balance' => 1000,
    ]);

    $coffeeCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Кавʼярні',
        'type' => 'expense',
    ]);
    CategoryRule::factory()->create([
        'user_id' => $user->id,
        'category_id' => $coffeeCategory->id,
        'transaction_type' => 'expense',
        'match_text' => 'coffee',
        'priority' => 100,
        'is_active' => true,
    ]);
    Budget::factory()->create([
        'user_id' => $user->id,
        'category_id' => $coffeeCategory->id,
        'amount' => 100,
        'currency' => 'UAH',
        'month' => null,
        'is_active' => true,
    ]);

    $expensePayload = [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-black-1',
            'statementItem' => [
                'id' => 'mono-tx-1',
                'time' => now()->timestamp,
                'description' => 'Specialty Coffee Bar',
                'mcc' => 5814,
                'amount' => -15000,
                'balance' => 1485000, // 14 850.00 API balance - 10 000.00 credit limit = 4 850.00 effective
            ],
        ],
    ];

    // First delivery creates transaction, updates balance, and sends budget exceeded Telegram alert
    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), $expensePayload)
        ->assertOk();

    // Duplicate delivery is idempotent and does not duplicate transaction or alert
    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), $expensePayload)
        ->assertOk();

    expect(Transaction::query()->where('external_id', 'mono-tx-1')->count())->toBe(1)
        ->and((float) $blackCard->fresh()->balance)->toBe(4850.0)
        ->and($blackCard->fresh()->last_synced_at)->not->toBeNull();

    $transaction = Transaction::query()->where('external_id', 'mono-tx-1')->firstOrFail();
    expect($transaction->category_id)->toBe($coffeeCategory->id)
        ->and((float) $transaction->amount)->toBe(150.0);

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '515151'
        && str_contains((string) $request['text'], '150%'));

    // Internal transfer between two connected Monobank cards arrives via two webhooks -> paired into one transfer
    $transferTime = now()->timestamp;

    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-black-1',
            'statementItem' => [
                'id' => 'mono-tr-out',
                'time' => $transferTime,
                'description' => 'На білу картку',
                'amount' => -50000,
                'balance' => 1435000,
            ],
        ],
    ])->assertOk();

    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-white-1',
            'statementItem' => [
                'id' => 'mono-tr-in',
                'time' => $transferTime + 2,
                'description' => 'З чорної картки',
                'amount' => 50000,
                'balance' => 150000,
            ],
        ],
    ])->assertOk();

    $transfer = Transaction::query()
        ->where('type', 'transfer')
        ->where('external_id', 'mono-tr-out')
        ->firstOrFail();

    expect($transfer->account_id)->toBe($blackCard->id)
        ->and($transfer->transfer_destination_account_id)->toBe($whiteCard->id)
        ->and($transfer->paired_external_id)->toBe('mono-tr-in')
        ->and((float) $whiteCard->fresh()->balance)->toBe(1500.0);
});

test('monobank webhook updates synced jar savings goal progress', function () {
    $user = User::factory()->create();
    $webhookToken = $user->ensureMonobankWebhookToken();

    $jarGoal = SavingsGoal::factory()->create([
        'user_id' => $user->id,
        'name' => 'Ноутбук',
        'external_source' => 'monobank_jar',
        'external_id' => 'jar-abc-1',
        'target_amount' => 5000,
        'current_amount' => 4500,
        'currency' => 'UAH',
        'is_completed' => false,
    ]);

    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'jar-abc-1',
            'statementItem' => [
                'id' => 'jar-tx-1',
                'time' => now()->timestamp,
                'description' => 'Поповнення банки',
                'amount' => 50000,
                'balance' => 500000,
            ],
        ],
    ])->assertOk();

    $jarGoal->refresh();

    expect((float) $jarGoal->current_amount)->toBe(5000.0)
        ->and($jarGoal->is_completed)->toBeTrue()
        ->and($jarGoal->last_synced_at)->not->toBeNull();
});

test('monobank set-webhooks command registers one webhook per unique token and requires HTTPS', function () {
    config([
        'services.monobank.base_url' => 'https://api.monobank.ua',
    ]);

    Http::fake([
        'https://api.monobank.ua/personal/webhook' => Http::response(['status' => 'ok']),
    ]);

    $user = User::factory()->create();

    Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => 'card-1',
        'sync_token' => 'shared-token',
    ]);
    Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => 'card-2',
        'sync_token' => 'shared-token',
    ]);

    $this->artisan('monobank:set-webhooks', ['url' => 'http://insecure.example.com'])
        ->expectsOutput('A public HTTPS URL is required to register Monobank webhooks.')
        ->assertFailed();

    $this->artisan('monobank:set-webhooks', ['url' => 'https://budget.example.com'])
        ->expectsOutput('Registered 1 Monobank webhook(s).')
        ->assertSuccessful();

    $expectedUrl = 'https://budget.example.com/webhooks/monobank/'.$user->fresh()->monobank_webhook_token;

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.monobank.ua/personal/webhook'
        && $request->hasHeader('X-Token', 'shared-token')
        && ($request['webHookUrl'] ?? null) === $expectedUrl);
});

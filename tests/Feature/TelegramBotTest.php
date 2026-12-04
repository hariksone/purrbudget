<?php

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Family\FamilyService;
use App\Services\Reports\NotificationDispatchService;
use App\Services\Telegram\TelegramAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('telegram webhook rejects requests without a valid secret token', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
        'services.telegram.webhook_secret' => 'super-secret',
    ]);

    $this->postJson(route('webhooks.telegram'), ['message' => ['text' => '/help']])
        ->assertForbidden();

    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'wrong-secret')
        ->postJson(route('webhooks.telegram'), ['message' => ['text' => '/help']])
        ->assertForbidden();
});

test('telegram bot links user via deep link and logs quick expense and income with budget alert', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
        'services.telegram.bot_username' => 'purrbudget_bot',
        'services.telegram.webhook_secret' => 'valid-secret',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $user = User::factory()->create([
        'name' => 'Тарас',
        'notify_budget_alerts' => true,
    ]);
    $cashAccount = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Готівка',
        'currency' => 'UAH',
        'opening_balance' => 1000,
        'balance' => 1000,
    ]);
    $user->update(['telegram_default_account_id' => $cashAccount->id]);

    $coffeeCategory = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Кавʼярні',
        'type' => 'expense',
    ]);
    CategoryRule::factory()->create([
        'user_id' => $user->id,
        'category_id' => $coffeeCategory->id,
        'transaction_type' => 'expense',
        'match_text' => 'кава',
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

    $deepLinkUrl = app(TelegramAuthService::class)->createDeepLinkUrl($user);
    parse_str((string) parse_url((string) $deepLinkUrl, PHP_URL_QUERY), $query);

    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 424242],
                'from' => ['id' => 424242, 'username' => 'taras_dev'],
                'text' => '/start '.$query['start'],
            ],
        ])
        ->assertOk();

    expect($user->fresh()->telegram_id)->toBe('424242')
        ->and($user->fresh()->telegram_chat_id)->toBe('424242');

    // Quick expense (triggers custom rule + budget exceeded alert)
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 424242],
                'from' => ['id' => 424242, 'username' => 'taras_dev'],
                'text' => '120,50 кава лате',
            ],
        ])
        ->assertOk();

    $expense = Transaction::query()->where('user_id', $user->id)->where('type', 'expense')->firstOrFail();

    expect((float) $expense->amount)->toBe(120.5)
        ->and($expense->category_id)->toBe($coffeeCategory->id)
        ->and($expense->note)->toBe('кава лате')
        ->and((float) $cashAccount->fresh()->balance)->toBe(879.5);

    // Quick income
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 424242],
                'from' => ['id' => 424242, 'username' => 'taras_dev'],
                'text' => '+5000 фріланс',
            ],
        ])
        ->assertOk();

    expect((float) $cashAccount->fresh()->balance)->toBe(5879.5);

    // Bot info commands: /balance, /budgets, /report
    foreach (['/balance', '/budgets', '/report'] as $command) {
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
            ->postJson(route('webhooks.telegram'), [
                'message' => [
                    'chat' => ['id' => 424242],
                    'from' => ['id' => 424242],
                    'text' => $command,
                ],
            ])
            ->assertOk();
    }

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && str_contains((string) $request['text'], '121%'));

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && str_contains((string) $request['text'], '5 879.50'));
});

test('telegram set webhook artisan command registers webhook with secret token', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
        'services.telegram.webhook_secret' => 'hook-secret',
    ]);

    Http::fake([
        'https://api.telegram.org/botbot-token/setWebhook' => Http::response(['ok' => true, 'result' => true]),
        'https://api.telegram.org/botbot-token/setMyCommands' => Http::response(['ok' => true, 'result' => true]),
    ]);

    $this->artisan('telegram:set-webhook', ['url' => 'https://purrbudget.test/webhooks/telegram'])
        ->expectsOutput('Telegram webhook registered at https://purrbudget.test/webhooks/telegram.')
        ->assertSuccessful();

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/setWebhook')
        && ($request['url'] ?? null) === 'https://purrbudget.test/webhooks/telegram'
        && ($request['secret_token'] ?? null) === 'hook-secret'
        && in_array('callback_query', $request['allowed_updates'] ?? [], true));

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/setMyCommands')
        && ($request['language_code'] ?? null) === 'uk');
});

test('telegram poll command fetches updates once and advances poll offset', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
    ]);

    $user = User::factory()->create([
        'telegram_id' => '606060',
        'telegram_chat_id' => '606060',
    ]);
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Cash',
        'currency' => 'UAH',
        'opening_balance' => 500,
        'balance' => 500,
    ]);

    Http::fake([
        'https://api.telegram.org/botbot-token/deleteWebhook' => Http::response(['ok' => true, 'result' => true]),
        'https://api.telegram.org/botbot-token/getUpdates' => Http::response([
            'ok' => true,
            'result' => [
                [
                    'update_id' => 9001,
                    'message' => [
                        'chat' => ['id' => 606060],
                        'from' => ['id' => 606060],
                        'text' => '75 кава',
                    ],
                ],
            ],
        ]),
        'https://api.telegram.org/botbot-token/sendMessage' => Http::response(['ok' => true]),
    ]);

    $this->artisan('telegram:poll', ['--once' => true])
        ->expectsOutput('Processed 1 Telegram updates.')
        ->assertSuccessful();

    expect((float) $account->fresh()->balance)->toBe(425.0)
        ->and(cache('telegram:poll_offset'))->toBe(9002);
});

test('telegram bot responds in the language configured in user profile settings', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
        'services.telegram.webhook_secret' => 'valid-secret',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $ukUser = User::factory()->create([
        'locale' => 'uk',
        'telegram_id' => '707001',
        'telegram_chat_id' => '707001',
    ]);
    $enUser = User::factory()->create([
        'locale' => 'en',
        'telegram_id' => '707002',
        'telegram_chat_id' => '707002',
    ]);

    // Force app locale to English and confirm Ukrainian user gets Ukrainian bot messages
    app()->setLocale('en');

    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 707001],
                'from' => ['id' => 707001],
                'text' => '/help',
            ],
        ])
        ->assertOk();

    // Force app locale to Ukrainian and confirm English user gets English bot messages
    app()->setLocale('uk');

    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 707002],
                'from' => ['id' => 707002],
                'text' => '/help',
            ],
        ])
        ->assertOk();

    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '707001'
        && str_contains((string) $request['text'], 'PurrBudget Telegram-бот')
        && str_contains((string) $request['text'], '150 кава'));

    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '707002'
        && str_contains((string) $request['text'], 'PurrBudget Telegram Bot')
        && str_contains((string) $request['text'], '150 coffee'));
});

test('family member receives shared family balance, budgets, reports, and can log expenses via Telegram bot', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
        'services.telegram.webhook_secret' => 'valid-secret',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $owner = User::factory()->create(['locale' => 'uk']);
    $member = User::factory()->create([
        'name' => 'Anna',
        'locale' => 'uk',
        'telegram_id' => '808001',
        'telegram_chat_id' => '808001',
        'telegram_reports_enabled' => true,
        'email_reports_enabled' => false,
    ]);

    $familyService = app(FamilyService::class);
    $family = $familyService->createFamily($owner, 'Наша сімʼя');
    $invitation = $familyService->createInvitation($family, $owner, 'editor');
    $familyService->acceptInvitation($invitation, $member);

    $sharedAccount = Account::factory()->create([
        'user_id' => $owner->id,
        'family_id' => $family->id,
        'name' => 'Сімейна картка',
        'currency' => 'UAH',
        'opening_balance' => 10000,
        'balance' => 10000,
    ]);
    $privateAccount = Account::factory()->create([
        'user_id' => $owner->id,
        'family_id' => null,
        'name' => 'Приватний рахунок',
        'currency' => 'UAH',
        'opening_balance' => 99999,
        'balance' => 99999,
    ]);

    $groceriesCategory = Category::query()
        ->where('user_id', $owner->id)
        ->where('system_key', 'expense_groceries')
        ->firstOrFail();

    Budget::factory()->create([
        'user_id' => $owner->id,
        'family_id' => $family->id,
        'category_id' => $groceriesCategory->id,
        'amount' => 5000,
        'currency' => 'UAH',
        'month' => null,
        'is_active' => true,
    ]);

    SavingsGoal::factory()->create([
        'user_id' => $owner->id,
        'family_id' => $family->id,
        'name' => 'Відпустка',
        'target_amount' => 30000,
        'current_amount' => 15000,
        'currency' => 'UAH',
        'target_date' => '2027-07-01',
        'is_completed' => false,
    ]);
    SavingsGoal::factory()->create([
        'user_id' => $owner->id,
        'family_id' => null,
        'name' => 'Приватна ціль',
        'target_amount' => 10000,
        'current_amount' => 5000,
        'currency' => 'UAH',
        'is_completed' => false,
    ]);

    Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $sharedAccount->id,
        'category_id' => $groceriesCategory->id,
        'created_by' => $owner->id,
        'type' => 'expense',
        'amount' => 1200,
        'happened_at' => now(),
    ]);
    Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $privateAccount->id,
        'category_id' => $groceriesCategory->id,
        'created_by' => $owner->id,
        'type' => 'expense',
        'amount' => 7777,
        'happened_at' => now(),
    ]);

    foreach (['/balance', '/budgets', '🎯 Цілі', '/report', '150 кава'] as $message) {
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
            ->postJson(route('webhooks.telegram'), [
                'message' => [
                    'chat' => ['id' => 808001],
                    'from' => ['id' => 808001],
                    'text' => $message,
                ],
            ])
            ->assertOk();
    }

    // Balance shows shared account & excludes owner's private account
    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '808001'
        && str_contains((string) $request['text'], 'Сімейна картка')
        && str_contains((string) $request['text'], '8 800.00')
        && ! str_contains((string) $request['text'], 'Приватний рахунок'));

    // Budgets shows shared family budget with spent amount
    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '808001'
        && str_contains((string) $request['text'], '1 200.00')
        && str_contains((string) $request['text'], '5 000.00'));

    // Goals shows shared family goal with progress bar & excludes owner's private goal
    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '808001'
        && str_contains((string) $request['text'], 'Відпустка')
        && str_contains((string) $request['text'], '15 000.00')
        && str_contains((string) $request['text'], '30 000.00')
        && str_contains((string) $request['text'], '50%')
        && str_contains((string) $request['text'], '01.07.2027')
        && ! str_contains((string) $request['text'], 'Приватна ціль'));

    // Report shows family expenses (1200) and excludes owner's private expense (7777)
    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '808001'
        && str_contains((string) $request['text'], 'Наша сімʼя')
        && str_contains((string) $request['text'], '1 200.00')
        && ! str_contains((string) $request['text'], '7 777.00'));

    // Quick expense from editor was recorded onto the shared account
    expect((float) $sharedAccount->fresh()->balance)->toBe(8650.0);

    $quickTx = Transaction::query()
        ->where('created_by', $member->id)
        ->where('account_id', $sharedAccount->id)
        ->firstOrFail();

    expect((float) $quickTx->amount)->toBe(150.0)
        ->and($quickTx->user_id)->toBe($owner->id);

    // Scheduled / manual report dispatch also includes shared family totals
    $result = app(NotificationDispatchService::class)->sendReportToUser($member, force: true);

    expect($result['telegram'])->toBeTrue();
    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '808001'
        && str_contains((string) $request['text'], '1 350.00'));
});

test('telegram bot supports reply keyboard buttons, report period inline buttons, and undo callback', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
        'services.telegram.webhook_secret' => 'valid-secret',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $user = User::factory()->create([
        'locale' => 'uk',
        'telegram_id' => '909001',
        'telegram_chat_id' => '909001',
    ]);
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Готівка',
        'currency' => 'UAH',
        'opening_balance' => 1000,
        'balance' => 1000,
    ]);

    // Tapping reply keyboard button "💰 Баланс"
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 909001],
                'from' => ['id' => 909001],
                'text' => '💰 Баланс',
            ],
        ])
        ->assertOk();

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && str_contains((string) $request['text'], 'Готівка')
        && ($request['reply_markup']['keyboard'][0][0]['text'] ?? null) === '💰 Баланс');

    // Tapping "📈 Звіт" sends inline period switcher buttons
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 909001],
                'from' => ['id' => 909001],
                'text' => '📈 Звіт',
            ],
        ])
        ->assertOk();

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && ($request['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null) === 'report:today');

    // Quick expense adds inline undo button
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 909001],
                'from' => ['id' => 909001],
                'text' => '200 обід',
            ],
        ])
        ->assertOk();

    $tx = Transaction::query()->where('user_id', $user->id)->firstOrFail();
    expect((float) $account->fresh()->balance)->toBe(800.0);

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && ($request['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null) === "tx:undo:{$tx->id}");

    // Tapping inline "report:today" answers callback and sends today's report
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'callback_query' => [
                'id' => 'cb-report-1',
                'from' => ['id' => 909001],
                'message' => ['chat' => ['id' => 909001]],
                'data' => 'report:today',
            ],
        ])
        ->assertOk();

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/answerCallbackQuery')
        && $request['callback_query_id'] === 'cb-report-1');

    // Tapping inline "tx:undo:{id}" deletes transaction and restores balance
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'callback_query' => [
                'id' => 'cb-undo-1',
                'from' => ['id' => 909001],
                'message' => ['chat' => ['id' => 909001]],
                'data' => "tx:undo:{$tx->id}",
            ],
        ])
        ->assertOk();

    expect(Transaction::query()->whereKey($tx->id)->exists())->toBeFalse()
        ->and((float) $account->fresh()->balance)->toBe(1000.0);

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/answerCallbackQuery')
        && $request['callback_query_id'] === 'cb-undo-1');
});

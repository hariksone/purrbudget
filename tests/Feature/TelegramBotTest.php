<?php

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Models\User;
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
    ]);

    $this->artisan('telegram:set-webhook', ['url' => 'https://purrbudget.test/webhooks/telegram'])
        ->expectsOutput('Telegram webhook registered at https://purrbudget.test/webhooks/telegram.')
        ->assertSuccessful();

    Http::assertSent(fn (HttpRequest $request): bool => $request['url'] === 'https://purrbudget.test/webhooks/telegram'
        && $request['secret_token'] === 'hook-secret');
});

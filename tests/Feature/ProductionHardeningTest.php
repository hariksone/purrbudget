<?php

use App\Models\Account;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Recurring\RecurringTransactionService;
use App\Services\Reports\NotificationDispatchService;
use App\Services\Telegram\TelegramBotService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\mock;

uses(RefreshDatabase::class);

test('monobank webhook returns 200 and saves transaction even when telegram API fails', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
    ]);

    Http::fake(function () {
        throw new ConnectionException('Telegram API unreachable');
    });

    $user = User::factory()->create([
        'telegram_id' => '991100',
        'telegram_chat_id' => '991100',
        'notify_monobank_transactions' => true,
        'notify_budget_alerts' => true,
    ]);
    $webhookToken = $user->ensureMonobankWebhookToken();

    Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-resilient-1',
        'sync_token' => 'token-resilient',
    ]);

    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-resilient-1',
            'statementItem' => [
                'id' => 'mono-resilient-tx-1',
                'time' => now()->timestamp,
                'description' => 'Coffee',
                'mcc' => 5814,
                'amount' => -9500,
                'balance' => 500000,
            ],
        ],
    ])->assertOk();

    expect(Transaction::query()->where('external_id', 'mono-resilient-tx-1')->exists())->toBeTrue();
});

test('telegram webhook returns 200 even when update processing throws', function () {
    config([
        'services.telegram.webhook_secret' => 'valid-secret',
    ]);

    mock(TelegramBotService::class)
        ->shouldReceive('handleUpdate')
        ->once()
        ->andThrow(new RuntimeException('Transient failure'));

    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valid-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 123],
                'from' => ['id' => 123],
                'text' => '/balance',
            ],
        ])
        ->assertOk()
        ->assertJson(['ok' => true]);
});

test('scheduled reports isolate per-user failures and all scheduled tasks prevent overlap', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
    ]);

    $failingUser = User::factory()->create([
        'timezone' => 'Europe/Kyiv',
        'telegram_id' => '7001',
        'telegram_chat_id' => '7001',
        'telegram_reports_enabled' => true,
        'email_reports_enabled' => false,
        'report_frequency' => 'none',
        'daily_report_enabled' => true,
        'daily_report_send_time' => '21:00',
    ]);
    $healthyUser = User::factory()->create([
        'timezone' => 'Europe/Kyiv',
        'telegram_id' => '7002',
        'telegram_chat_id' => '7002',
        'telegram_reports_enabled' => true,
        'email_reports_enabled' => false,
        'report_frequency' => 'none',
        'daily_report_enabled' => true,
        'daily_report_send_time' => '21:00',
    ]);

    Http::fake(function ($request) {
        if (($request['chat_id'] ?? null) === '7001') {
            throw new ConnectionException('Simulated Telegram failure for user 1');
        }

        return Http::response(['ok' => true]);
    });

    $sentCount = app(NotificationDispatchService::class)
        ->dispatchScheduledReports(Carbon::parse('2026-12-07 19:05:00', 'UTC'));

    expect($sentCount)->toBe(1)
        ->and($failingUser->fresh()->last_daily_report_sent_at)->toBeNull()
        ->and($healthyUser->fresh()->last_daily_report_sent_at)->not->toBeNull();

    $scheduledEvents = collect(app(Schedule::class)->events());

    foreach (['monobank:dispatch-syncs', 'recurring:process-due', 'currency:sync-rates', 'reports:send-scheduled'] as $cmd) {
        $event = $scheduledEvents->first(fn ($item): bool => str_contains($item->command, $cmd));
        expect($event)->not->toBeNull()
            ->and($event->withoutOverlapping)->toBeTrue();
    }
});

test('automatic recurring processing evaluates due date in each users preferred timezone', function () {
    $kyivUser = User::factory()->create(['timezone' => 'Europe/Kyiv']);
    $nyUser = User::factory()->create(['timezone' => 'America/New_York']);

    $kyivAccount = Account::factory()->create(['user_id' => $kyivUser->id, 'currency' => 'UAH']);
    $nyAccount = Account::factory()->create(['user_id' => $nyUser->id, 'currency' => 'USD']);

    $kyivRecurring = RecurringTransaction::factory()->create([
        'user_id' => $kyivUser->id,
        'account_id' => $kyivAccount->id,
        'type' => 'expense',
        'name' => 'Kyiv Sub',
        'amount' => 199,
        'frequency' => 'monthly',
        'interval' => 1,
        'next_run_at' => '2026-12-08',
        'auto_create' => true,
        'is_active' => true,
    ]);
    $nyRecurring = RecurringTransaction::factory()->create([
        'user_id' => $nyUser->id,
        'account_id' => $nyAccount->id,
        'type' => 'expense',
        'name' => 'NY Sub',
        'amount' => 15,
        'frequency' => 'monthly',
        'interval' => 1,
        'next_run_at' => '2026-12-08',
        'auto_create' => true,
        'is_active' => true,
    ]);

    // 2026-12-07 22:30 UTC === 2026-12-08 00:30 Europe/Kyiv (due!) & 2026-12-07 17:30 America/New_York (not due yet!)
    $processed = app(RecurringTransactionService::class)
        ->processDueAutomaticTransactions(Carbon::parse('2026-12-07 22:30:00', 'UTC'));

    expect($processed)->toBe(1)
        ->and($kyivRecurring->fresh()->next_run_at?->toDateString())->toBe('2027-01-08')
        ->and($nyRecurring->fresh()->next_run_at?->toDateString())->toBe('2026-12-08');
});

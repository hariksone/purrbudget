<?php

use App\Jobs\SyncMonobankAccount;
use App\Mail\BudgetSummaryReportMail;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Reports\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

test('scheduled reports send email and telegram summaries on schedule without duplicates and skip synthetic emails', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
    ]);

    Mail::fake();
    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $weeklyUser = User::factory()->create([
        'email' => 'weekly@example.com',
        'telegram_id' => '101010',
        'telegram_chat_id' => '101010',
        'email_reports_enabled' => true,
        'telegram_reports_enabled' => true,
        'report_frequency' => 'weekly',
    ]);
    $telegramOnlyUser = User::factory()->create([
        'email' => 'tg_202020@telegram.purrbudget.local',
        'telegram_id' => '202020',
        'telegram_chat_id' => '202020',
        'email_reports_enabled' => true,
        'telegram_reports_enabled' => true,
        'report_frequency' => 'weekly',
    ]);
    $monthlyUser = User::factory()->create([
        'email' => 'monthly@example.com',
        'email_reports_enabled' => true,
        'telegram_reports_enabled' => false,
        'report_frequency' => 'monthly',
    ]);

    $account = Account::factory()->create([
        'user_id' => $weeklyUser->id,
        'name' => 'Mono Broken',
        'sync_source' => 'monobank',
        'sync_failed_at' => now(),
    ]);
    $category = Category::factory()->create([
        'user_id' => $weeklyUser->id,
        'name' => 'Dining Out',
        'type' => 'expense',
    ]);
    Budget::factory()->create([
        'user_id' => $weeklyUser->id,
        'category_id' => $category->id,
        'amount' => 500,
        'currency' => 'UAH',
    ]);

    $monday = Carbon::parse('2026-08-10 09:00:00'); // Monday
    Transaction::factory()->create([
        'user_id' => $weeklyUser->id,
        'account_id' => $account->id,
        'category_id' => $category->id,
        'type' => 'expense',
        'amount' => 600,
        'happened_at' => $monday->copy()->subDays(2),
    ]);

    $service = app(NotificationDispatchService::class);

    // Monday run: weekly users receive reports; monthly user waits for 1st of month
    expect($service->dispatchScheduledReports($monday))->toBe(2);

    Mail::assertSent(BudgetSummaryReportMail::class, 1);
    Mail::assertSent(BudgetSummaryReportMail::class, fn (BudgetSummaryReportMail $mail): bool => $mail->hasTo('weekly@example.com')
        && in_array('Mono Broken', $mail->summary['failed_monobank_accounts'], true)
        && count($mail->summary['budget_alerts']) === 1);

    Http::assertSentCount(2);

    // Re-running on the same Monday does not double-send
    expect($service->dispatchScheduledReports($monday))->toBe(0);

    // 1st of the month sends monthly user's report
    $firstOfMonth = Carbon::parse('2026-09-01 09:00:00');
    expect($service->dispatchScheduledReports($firstOfMonth))->toBe(1);

    Mail::assertSent(BudgetSummaryReportMail::class, fn (BudgetSummaryReportMail $mail): bool => $mail->hasTo('monthly@example.com'));

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($scheduledEvent): bool => str_contains($scheduledEvent->command, 'reports:send-scheduled'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 9 * * *');
});

test('failed monobank sync job sends a throttled telegram alert to account owner', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $user = User::factory()->create([
        'telegram_id' => '303030',
        'telegram_chat_id' => '303030',
        'notify_monobank_failures' => true,
    ]);
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Mono Platinum',
        'sync_source' => 'monobank',
    ]);

    $job = new SyncMonobankAccount($account->id);
    $job->failed(new RuntimeException('Monobank API 429 Too Many Requests'));
    $job->failed(new RuntimeException('Second failure within throttle window'));

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '303030'
        && str_contains((string) $request['text'], 'Mono Platinum'));
});

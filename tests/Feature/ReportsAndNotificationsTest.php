<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Jobs\SyncMonobankAccount;
use App\Mail\BudgetSummaryReportMail;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Reports\BudgetReportService;
use App\Services\Reports\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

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
        ->and($event->expression)->toBe('* * * * *');
});

test('user can receive both weekly and daily reports at different times without blocking each other', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $combinedUser = User::factory()->create([
        'locale' => 'uk',
        'timezone' => 'Europe/Kyiv',
        'telegram_id' => '404001',
        'telegram_chat_id' => '404001',
        'telegram_reports_enabled' => true,
        'email_reports_enabled' => false,
        'report_frequency' => 'weekly',
        'report_send_time' => '09:00',
        'daily_report_enabled' => true,
        'daily_report_send_time' => '21:30',
    ]);

    $dailyOnlyMorningUser = User::factory()->create([
        'locale' => 'uk',
        'timezone' => 'Europe/Kyiv',
        'telegram_id' => '404002',
        'telegram_chat_id' => '404002',
        'telegram_reports_enabled' => true,
        'email_reports_enabled' => false,
        'report_frequency' => 'none',
        'daily_report_enabled' => true,
        'daily_report_send_time' => '08:30',
    ]);

    $account = Account::factory()->create([
        'user_id' => $combinedUser->id,
        'currency' => 'UAH',
    ]);

    // Monday, 2026-12-07 expense
    Transaction::factory()->create([
        'user_id' => $combinedUser->id,
        'account_id' => $account->id,
        'created_by' => $combinedUser->id,
        'type' => 'expense',
        'amount' => 250,
        'happened_at' => '2026-12-07 12:00:00',
    ]);

    $service = app(NotificationDispatchService::class);

    // Monday 08:29 Kyiv (06:29 UTC) -> nobody due yet
    expect($service->dispatchScheduledReports(Carbon::parse('2026-12-07 06:29:00', 'UTC')))->toBe(0);

    // Monday 08:30 Kyiv (06:30 UTC) -> daily-only morning user gets yesterday's summary (06.12.2026)
    expect($service->dispatchScheduledReports(Carbon::parse('2026-12-07 06:30:00', 'UTC')))->toBe(1);

    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '404002'
        && str_contains((string) $request['text'], '06.12.2026'));

    // Monday 09:00 Kyiv (07:00 UTC) -> combined user gets their weekly report (30.11.2026 – 06.12.2026), daily waits until 21:30
    expect($service->dispatchScheduledReports(Carbon::parse('2026-12-07 07:00:00', 'UTC')))->toBe(1);

    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '404001'
        && str_contains((string) $request['text'], '30.11.2026')
        && str_contains((string) $request['text'], '06.12.2026'));

    // Monday 21:29 Kyiv (19:29 UTC) -> evening daily report not due yet
    expect($service->dispatchScheduledReports(Carbon::parse('2026-12-07 19:29:00', 'UTC')))->toBe(0);

    // Monday 21:30 Kyiv (19:30 UTC) -> combined user ALSO gets today's daily report (07.12.2026) with 250 UAH expense
    expect($service->dispatchScheduledReports(Carbon::parse('2026-12-07 19:30:00', 'UTC')))->toBe(1);

    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '404001'
        && str_contains((string) $request['text'], '07.12.2026')
        && str_contains((string) $request['text'], '250.00'));

    // Monday 21:45 Kyiv -> no duplicates for either report
    expect($service->dispatchScheduledReports(Carbon::parse('2026-12-07 19:45:00', 'UTC')))->toBe(0);

    // Tuesday 21:30 Kyiv -> both users get daily reports, weekly is not due on Tuesday
    expect($service->dispatchScheduledReports(Carbon::parse('2026-12-08 19:30:00', 'UTC')))->toBe(2);
});

test('manual send-now report or a previous Friday report does not block Monday scheduled weekly report', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $user = User::factory()->create([
        'locale' => 'uk',
        'timezone' => 'Europe/Kyiv',
        'telegram_id' => '505001',
        'telegram_chat_id' => '505001',
        'telegram_reports_enabled' => true,
        'email_reports_enabled' => false,
        'report_frequency' => 'weekly',
        'report_send_time' => '07:00',
        // Simulates a manual report previously recorded on Friday Dec 4
        'last_report_sent_at' => Carbon::parse('2026-12-04 12:47:00', 'UTC'),
    ]);

    $service = app(NotificationDispatchService::class);

    // Manual "Send report now" on Monday 06:50 Kyiv does NOT overwrite last_report_sent_at
    $manualResult = $service->sendReportToUser(
        $user,
        force: true,
        sentAt: Carbon::parse('2026-12-07 04:50:00', 'UTC'),
    );

    expect($manualResult['telegram'])->toBeTrue()
        ->and($user->fresh()->last_report_sent_at?->toIso8601String())->toBe('2026-12-04T12:47:00+00:00');

    // Scheduled weekly report on Monday 07:00 Kyiv (05:00 UTC) MUST still be sent
    expect($service->dispatchScheduledReports(Carbon::parse('2026-12-07 05:00:00', 'UTC')))->toBe(1);

    // Next minute on the same Monday does not double-send
    expect($service->dispatchScheduledReports(Carbon::parse('2026-12-07 05:01:00', 'UTC')))->toBe(0);
});

test('cross-month weekly report evaluates monthly budget alerts only for the report end month in user timezone', function () {
    $user = User::factory()->create([
        'locale' => 'uk',
        'timezone' => 'Europe/Kyiv',
        'base_currency' => 'UAH',
    ]);

    $account = Account::factory()->create([
        'user_id' => $user->id,
        'currency' => 'UAH',
    ]);

    $taxi = Category::factory()->create([
        'user_id' => $user->id,
        'name' => 'Таксі',
        'type' => 'expense',
    ]);

    Budget::factory()->create([
        'user_id' => $user->id,
        'category_id' => $taxi->id,
        'amount' => 5000,
        'currency' => 'UAH',
        'month' => '2026-12',
        'is_active' => true,
    ]);

    // November expenses (including Nov 30 at 20:00 Kyiv = 18:00 UTC) must NOT count toward December's monthly budget
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $taxi->id,
        'type' => 'expense',
        'amount' => 2500,
        'happened_at' => '2026-11-15 10:00:00',
    ]);
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $taxi->id,
        'type' => 'expense',
        'amount' => 500,
        'happened_at' => '2026-11-30 18:00:00',
    ]);

    // December expense inside weekly report 30.11.2026 – 06.12.2026 (64% of 5000 -> ok, no alert)
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $taxi->id,
        'type' => 'expense',
        'amount' => 3191,
        'happened_at' => '2026-12-03 10:00:00',
    ]);

    $summary = app(BudgetReportService::class)->buildSummary(
        $user,
        Carbon::parse('2026-11-30 00:00:00', 'Europe/Kyiv'),
        Carbon::parse('2026-12-06 23:59:59', 'Europe/Kyiv'),
    );

    // Total Taxi in week (Nov 30 + Dec 3) is 3691, while December budget spent is only 3191 (64% -> no alert!)
    expect($summary['budget_alerts'])->toBeEmpty();

    // Add another 1000 UAH in December -> 4191 / 5000 = 83.8% -> warning alert for December only (not 7191!)
    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $taxi->id,
        'type' => 'expense',
        'amount' => 1000,
        'happened_at' => '2026-12-05 10:00:00',
    ]);

    $summaryWithAlert = app(BudgetReportService::class)->buildSummary(
        $user,
        Carbon::parse('2026-11-30 00:00:00', 'Europe/Kyiv'),
        Carbon::parse('2026-12-06 23:59:59', 'Europe/Kyiv'),
    );

    expect($summaryWithAlert['budget_alerts'])->toHaveCount(1)
        ->and($summaryWithAlert['budget_alerts'][0]['status'])->toBe('warning')
        ->and($summaryWithAlert['budget_alerts'][0]['spent_formatted'])->toContain('4 191.00');
});

test('user can configure both weekly and daily reports with separate send times in profile settings', function () {
    $user = User::factory()->create([
        'base_currency' => 'UAH',
        'report_frequency' => 'weekly',
        'report_send_time' => '09:00',
        'daily_report_enabled' => false,
        'daily_report_send_time' => '21:00',
    ]);

    $this->actingAs($user);

    Livewire::test(EditProfile::class)
        ->fillForm([
            'name' => $user->name,
            'email' => $user->email,
            'locale' => 'uk',
            'timezone' => 'Europe/Kyiv',
            'base_currency' => 'UAH',
            'report_frequency' => 'weekly',
            'report_send_time' => '09:30',
            'daily_report_enabled' => true,
            'daily_report_send_time' => '21:15',
            'telegram_reports_enabled' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->fresh()->report_frequency)->toBe('weekly')
        ->and($user->fresh()->report_send_time)->toBe('09:30')
        ->and($user->fresh()->daily_report_enabled)->toBeTrue()
        ->and($user->fresh()->daily_report_send_time)->toBe('21:15');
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

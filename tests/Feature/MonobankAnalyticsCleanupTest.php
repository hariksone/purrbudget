<?php

use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Filament\Widgets\BudgetOverview;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budgets\BudgetProgressService;
use App\Services\Family\FamilyService;
use App\Services\Reports\BudgetReportService;
use App\Support\MoneyFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('monobank webhooks pair transfers across shared family member cards without duplicating on redelivery', function () {
    $owner = User::factory()->create(['name' => 'Igor']);
    $partner = User::factory()->create(['name' => 'Anna']);

    $familyService = app(FamilyService::class);
    $family = $familyService->createFamily($owner, 'Мяу');
    $invite = $familyService->createInvitation($family, $owner, 'editor');
    $familyService->acceptInvitation($invite, $partner);

    $ownerToken = $owner->ensureMonobankWebhookToken();
    $partnerToken = $partner->ensureMonobankWebhookToken();

    $ownerCard = Account::factory()->create([
        'user_id' => $owner->id,
        'family_id' => $family->id,
        'name' => 'Mono Igor',
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-igor-1',
        'sync_token' => 'token-igor',
    ]);
    $partnerCard = Account::factory()->create([
        'user_id' => $partner->id,
        'family_id' => $family->id,
        'name' => 'Mono Anna',
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-anna-1',
        'sync_token' => 'token-anna',
    ]);

    $timestamp = now()->timestamp;

    $this->postJson(route('webhooks.monobank', ['token' => $ownerToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-igor-1',
            'statementItem' => [
                'id' => 'family-tr-out',
                'time' => $timestamp,
                'description' => 'Переказ на картку',
                'mcc' => 4829,
                'amount' => -2087900,
                'balance' => 897000,
            ],
        ],
    ])->assertOk();

    $partnerPayload = [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-anna-1',
            'statementItem' => [
                'id' => 'family-tr-in',
                'time' => $timestamp,
                'description' => 'З Чорної картки',
                'mcc' => 4829,
                'amount' => 2087900,
                'balance' => 2747700,
            ],
        ],
    ];

    $this->postJson(route('webhooks.monobank', ['token' => $partnerToken]), $partnerPayload)->assertOk();
    // Redelivering partner's leg must recognize paired_external_id across family users
    $this->postJson(route('webhooks.monobank', ['token' => $partnerToken]), $partnerPayload)->assertOk();

    expect(Transaction::query()->count())->toBe(1);

    $transfer = Transaction::query()->firstOrFail();

    expect($transfer->type)->toBe('transfer')
        ->and((int) $transfer->account_id)->toBe($ownerCard->id)
        ->and((int) $transfer->transfer_destination_account_id)->toBe($partnerCard->id)
        ->and($transfer->external_id)->toBe('family-tr-out')
        ->and($transfer->paired_external_id)->toBe('family-tr-in')
        ->and((float) $transfer->amount)->toBe(20879.0);
});

test('excluded transactions are auto-flagged for monobank migrations and jar payouts and omitted from analytics, budgets, and reports', function () {
    $user = User::factory()->create([
        'locale' => 'uk',
        'timezone' => 'Europe/Kyiv',
        'base_currency' => 'UAH',
    ]);
    $webhookToken = $user->ensureMonobankWebhookToken();

    $card = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Mono Black',
        'currency' => 'UAH',
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-excl-1',
        'sync_token' => 'token-excl',
        'balance' => 10000,
    ]);

    $otherExpenseCategory = Category::query()
        ->where('user_id', $user->id)
        ->where('system_key', 'expense_other')
        ->firstOrFail();

    Budget::factory()->create([
        'user_id' => $user->id,
        'category_id' => $otherExpenseCategory->id,
        'amount' => 1000,
        'currency' => 'UAH',
        'month' => null,
        'is_active' => true,
    ]);

    $nowTs = now()->timestamp;

    // Real expense: 200 UAH
    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-excl-1',
            'statementItem' => [
                'id' => 'real-exp-1',
                'time' => $nowTs,
                'description' => 'Звичайна покупка',
                'mcc' => 9999,
                'amount' => -20000,
                'balance' => 980000,
            ],
        ],
    ])->assertOk();

    // Technical account migration pair: +9927 / -9927 -> auto-excluded
    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-excl-1',
            'statementItem' => [
                'id' => 'mig-out-1',
                'time' => $nowTs,
                'description' => 'Списання коштів в рамках міграції рахунку',
                'mcc' => 4829,
                'amount' => -992700,
                'balance' => 980000,
            ],
        ],
    ])->assertOk();

    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-excl-1',
            'statementItem' => [
                'id' => 'mig-in-1',
                'time' => $nowTs,
                'description' => 'Зарахування коштів в рамках міграції рахунку',
                'mcc' => 4829,
                'amount' => 992700,
                'balance' => 980000,
            ],
        ],
    ])->assertOk();

    // Jar payout: +31879 -> auto-excluded
    $this->postJson(route('webhooks.monobank', ['token' => $webhookToken]), [
        'type' => 'StatementItem',
        'data' => [
            'account' => 'mono-excl-1',
            'statementItem' => [
                'id' => 'jar-payout-1',
                'time' => $nowTs,
                'description' => 'Виплата банки «На все»',
                'mcc' => 4829,
                'amount' => 3187900,
                'balance' => 4167900,
            ],
        ],
    ])->assertOk();

    expect(Transaction::query()->where('external_id', 'real-exp-1')->firstOrFail()->exclude_from_analytics)->toBeFalse()
        ->and(Transaction::query()->where('external_id', 'mig-out-1')->firstOrFail()->exclude_from_analytics)->toBeTrue()
        ->and(Transaction::query()->where('external_id', 'mig-in-1')->firstOrFail()->exclude_from_analytics)->toBeTrue()
        ->and(Transaction::query()->where('external_id', 'jar-payout-1')->firstOrFail()->exclude_from_analytics)->toBeTrue();

    // Budget progress sees only 200 UAH, NOT 10,127 UAH
    $progress = app(BudgetProgressService::class)->progressForUser($user);
    expect($progress)->toHaveCount(1)
        ->and($progress[0]['spent'])->toBe(200.0)
        ->and($progress[0]['status'])->toBe('ok');

    // Report summary sees 0 income and 200 expense
    $summary = app(BudgetReportService::class)->buildSummary($user, now()->startOfMonth(), now()->endOfMonth());
    expect($summary['income_primary'])->toBe(MoneyFormatter::format(0, 'UAH'))
        ->and($summary['expenses_primary'])->toBe(MoneyFormatter::format(200, 'UAH'));

    // Dashboard BudgetOverview sees only 200 UAH expense
    $this->actingAs($user);

    Livewire::test(BudgetOverview::class)
        ->assertSee(MoneyFormatter::format(200, 'UAH'))
        ->assertDontSee(MoneyFormatter::format(9927, 'UAH'))
        ->assertDontSee(MoneyFormatter::format(31879, 'UAH'));

    // Transactions page summary excludes flagged items from sums and supports toggling exclusion
    $realTx = Transaction::query()->where('external_id', 'real-exp-1')->firstOrFail();

    $component = Livewire::test(ManageTransactions::class)
        ->assertSee(MoneyFormatter::format(200, 'UAH'))
        ->assertSee(__('budget.transactions.excluded_badge'))
        ->callTableAction('toggleAnalyticsExclusion', $realTx);

    expect($realTx->fresh()->exclude_from_analytics)->toBeTrue();

    $component->assertSee(MoneyFormatter::format(0, 'UAH'));
});

test('monobank cleanup command pairs legacy family transfers, excludes migrations/jars, and recategorizes refunds and ukrainian mccs', function () {
    $owner = User::factory()->create(['name' => 'Igor']);
    $partner = User::factory()->create(['name' => 'Anna']);

    $familyService = app(FamilyService::class);
    $family = $familyService->createFamily($owner, 'Мяу');
    $invite = $familyService->createInvitation($family, $owner, 'editor');
    $familyService->acceptInvitation($invite, $partner);

    $ownerCard = Account::factory()->create([
        'user_id' => $owner->id,
        'family_id' => $family->id,
        'currency' => 'UAH',
        'sync_source' => 'monobank',
    ]);
    $partnerCard = Account::factory()->create([
        'user_id' => $partner->id,
        'family_id' => $family->id,
        'currency' => 'UAH',
        'sync_source' => 'monobank',
    ]);

    $ownerOtherExpense = Category::query()->where('user_id', $owner->id)->where('system_key', 'expense_other')->firstOrFail();
    $ownerOtherIncome = Category::query()->where('user_id', $owner->id)->where('system_key', 'income_other')->firstOrFail();
    $partnerOtherIncome = Category::query()->where('user_id', $partner->id)->where('system_key', 'income_other')->firstOrFail();

    // Legacy unpaired family transfer
    $trOut = Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $ownerCard->id,
        'category_id' => $ownerOtherExpense->id,
        'type' => 'expense',
        'external_source' => 'monobank',
        'external_id' => 'leg-out-1',
        'amount' => 5000,
        'note' => 'Переказ на картку',
        'happened_at' => '2026-11-30 16:18:48',
    ]);
    $trIn = Transaction::factory()->create([
        'user_id' => $partner->id,
        'account_id' => $partnerCard->id,
        'category_id' => $partnerOtherIncome->id,
        'type' => 'income',
        'external_source' => 'monobank',
        'external_id' => 'leg-in-1',
        'amount' => 5000,
        'note' => 'З Чорної картки',
        'happened_at' => '2026-11-30 16:18:48',
    ]);

    // Legacy migration & jar payout
    $migrationTx = Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $ownerCard->id,
        'category_id' => $ownerOtherExpense->id,
        'type' => 'expense',
        'external_source' => 'monobank',
        'external_id' => 'leg-mig-1',
        'amount' => 9927,
        'note' => 'Списання коштів в рамках міграції рахунку',
        'happened_at' => '2026-12-02 09:41:17',
    ]);
    $jarTx = Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $ownerCard->id,
        'category_id' => $ownerOtherIncome->id,
        'type' => 'income',
        'external_source' => 'monobank',
        'external_id' => 'leg-jar-1',
        'amount' => 31879,
        'note' => 'Виплата банки «На все»',
        'happened_at' => '2026-11-30 16:17:42',
    ]);

    // Legacy mis-categorized items in "Other"
    $refundTx = Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $ownerCard->id,
        'category_id' => $ownerOtherIncome->id,
        'type' => 'income',
        'external_source' => 'monobank',
        'external_id' => 'leg-ref-1',
        'amount' => 827.28,
        'note' => 'Скасування. Glovo',
        'external_payload' => ['description' => 'Скасування. Glovo', 'mcc' => 5811],
        'happened_at' => '2026-12-05 23:55:09',
    ]);
    $megogoTx = Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $ownerCard->id,
        'category_id' => $ownerOtherExpense->id,
        'type' => 'expense',
        'external_source' => 'monobank',
        'external_id' => 'leg-sub-1',
        'amount' => 99,
        'note' => 'MEGOGO',
        'external_payload' => ['description' => 'MEGOGO', 'mcc' => 7841],
        'happened_at' => '2026-12-01 10:00:00',
    ]);
    $avroraTx = Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $ownerCard->id,
        'category_id' => $ownerOtherExpense->id,
        'type' => 'expense',
        'external_source' => 'monobank',
        'external_id' => 'leg-home-1',
        'amount' => 195,
        'note' => 'Аврора',
        'external_payload' => ['description' => 'Аврора', 'mcc' => 5310],
        'happened_at' => '2026-12-02 10:00:00',
    ]);
    $hostingTx = Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $ownerCard->id,
        'category_id' => $ownerOtherExpense->id,
        'type' => 'expense',
        'external_source' => 'monobank',
        'external_id' => 'leg-net-1',
        'amount' => 315,
        'note' => 'UKRAINE.COM.UA',
        'external_payload' => ['description' => 'UKRAINE.COM.UA', 'mcc' => 4816],
        'happened_at' => '2026-12-03 10:00:00',
    ]);
    $carWashTx = Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $ownerCard->id,
        'category_id' => $ownerOtherExpense->id,
        'type' => 'expense',
        'external_source' => 'monobank',
        'external_id' => 'leg-auto-1',
        'amount' => 150,
        'note' => 'LIQPAY*Hose_mco',
        'external_payload' => ['description' => 'LIQPAY*Hose_mco', 'mcc' => 7542],
        'happened_at' => '2026-12-04 10:00:00',
    ]);

    // Dry run reports exact numbers without changing records
    $this->artisan('monobank:cleanup-transactions', ['--dry-run' => true])
        ->expectsOutput('[Dry run] Paired transfers: 1. Excluded from analytics: 2. Re-categorized: 5.')
        ->assertSuccessful();

    expect(Transaction::query()->whereKey($trIn->id)->exists())->toBeTrue()
        ->and($migrationTx->fresh()->exclude_from_analytics)->toBeFalse();

    // Real run applies all cleanups
    $this->artisan('monobank:cleanup-transactions')
        ->expectsOutput('Paired transfers: 1. Excluded from analytics: 2. Re-categorized: 5.')
        ->assertSuccessful();

    expect($trOut->fresh()->type)->toBe('transfer')
        ->and((int) $trOut->fresh()->transfer_destination_account_id)->toBe($partnerCard->id)
        ->and($trOut->fresh()->paired_external_id)->toBe('leg-in-1')
        ->and(Transaction::query()->whereKey($trIn->id)->exists())->toBeFalse()
        ->and($migrationTx->fresh()->exclude_from_analytics)->toBeTrue()
        ->and($jarTx->fresh()->exclude_from_analytics)->toBeTrue()
        ->and($refundTx->fresh()->category?->system_key)->toBe('income_refund')
        ->and($megogoTx->fresh()->category?->system_key)->toBe('expense_subscriptions')
        ->and($avroraTx->fresh()->category?->system_key)->toBe('expense_home')
        ->and($hostingTx->fresh()->category?->system_key)->toBe('expense_internet')
        ->and($carWashTx->fresh()->category?->system_key)->toBe('expense_auto');

    // Second run is a no-op (idempotent)
    $this->artisan('monobank:cleanup-transactions')
        ->expectsOutput('Paired transfers: 0. Excluded from analytics: 0. Re-categorized: 0.')
        ->assertSuccessful();
});

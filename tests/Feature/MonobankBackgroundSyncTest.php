<?php

use App\Jobs\SyncMonobankAccount;
use App\Models\Account;
use App\Models\User;
use App\Services\Monobank\MonobankSyncService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\mock;

uses(RefreshDatabase::class);

test('scheduled command immediately syncs configured monobank accounts, isolates failures, and respects per-token rate limit', function () {
    $user = User::factory()->create();
    $firstAccount = Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-1',
        'sync_token' => 'test-token-1',
    ]);
    $secondAccount = Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-2',
        'sync_token' => 'test-token-2',
        'last_synced_at' => now()->subMinutes(10),
    ]);
    Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-2-extra',
        'sync_token' => 'test-token-2',
        'last_synced_at' => now()->subMinutes(5),
    ]);
    Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => null,
        'sync_token' => 'test-token-3',
    ]);
    Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => null,
    ]);

    mock(MonobankSyncService::class)
        ->shouldReceive('syncAccount')
        ->once()
        ->withArgs(fn (Account $syncedAccount, mixed $importFrom, int $userId): bool => $syncedAccount->is($firstAccount) && $importFrom === null && $userId === $user->id)
        ->andThrow(new RuntimeException('Monobank timeout'))
        ->shouldReceive('syncAccount')
        ->once()
        ->withArgs(fn (Account $syncedAccount, mixed $importFrom, int $userId): bool => $syncedAccount->is($secondAccount) && $importFrom === null && $userId === $user->id);

    $this->artisan('monobank:dispatch-syncs')
        ->expectsOutput('Synced 1 Monobank account(s). Failed: 1. Skipped (rate-limit): 1.')
        ->assertSuccessful();
});

test('background monobank job syncs its account', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-1',
        'sync_token' => 'test-token',
    ]);

    mock(MonobankSyncService::class)
        ->shouldReceive('syncAccount')
        ->once()
        ->withArgs(fn (Account $syncedAccount, mixed $importFrom, int $userId): bool => $syncedAccount->is($account) && $importFrom === null && $userId === $user->id);

    app(SyncMonobankAccount::class, ['accountId' => $account->id])
        ->handle(app(MonobankSyncService::class));
});

test('monobank dispatch command is scheduled every five minutes', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($scheduledEvent): bool => str_contains($scheduledEvent->command, 'monobank:dispatch-syncs'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *');
});

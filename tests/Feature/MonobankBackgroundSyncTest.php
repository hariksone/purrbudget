<?php

use App\Jobs\SyncMonobankAccount;
use App\Models\Account;
use App\Models\User;
use App\Services\Monobank\MonobankSyncService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\mock;

uses(RefreshDatabase::class);

test('scheduled command queues only configured monobank accounts', function () {
    Queue::fake();

    $user = User::factory()->create();
    $synchronizedAccount = Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => 'mono-1',
        'sync_token' => 'test-token',
    ]);
    Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => 'monobank',
        'external_account_id' => null,
        'sync_token' => 'test-token',
    ]);
    Account::factory()->create([
        'user_id' => $user->id,
        'sync_source' => null,
    ]);

    $this->artisan('monobank:dispatch-syncs')
        ->expectsOutput('Queued 1 Monobank account syncs.')
        ->assertSuccessful();

    Queue::assertPushed(
        SyncMonobankAccount::class,
        fn (SyncMonobankAccount $job): bool => $job->accountId === $synchronizedAccount->id,
    );
    Queue::assertPushed(SyncMonobankAccount::class, 1);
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

test('monobank dispatch command is scheduled hourly', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($scheduledEvent): bool => str_contains($scheduledEvent->command, 'monobank:dispatch-syncs'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *');
});

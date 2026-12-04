<?php

namespace App\Jobs;

use App\Models\Account;
use App\Services\Monobank\MonobankSyncService;
use App\Services\Reports\NotificationDispatchService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncMonobankAccount implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900];

    public int $uniqueFor = 3600;

    public function __construct(public int $accountId) {}

    public function handle(MonobankSyncService $monobankSyncService): void
    {
        $account = Account::query()
            ->whereKey($this->accountId)
            ->where('sync_source', 'monobank')
            ->whereNotNull('user_id')
            ->first();

        if ($account === null) {
            return;
        }

        $monobankSyncService->syncAccount($account, userId: $account->user_id);
    }

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Scheduled Monobank sync failed.', [
            'account_id' => $this->accountId,
            'exception' => $exception?->getMessage(),
        ]);

        $account = Account::query()->with('user')->find($this->accountId);

        if ($account instanceof Account) {
            app(NotificationDispatchService::class)->notifyMonobankSyncFailure(
                $account,
                $exception?->getMessage(),
            );
        }
    }
}

<?php

namespace App\Console\Commands;

use App\Jobs\SyncMonobankAccount;
use App\Models\Account;
use App\Services\Monobank\MonobankSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('monobank:dispatch-syncs')]
#[Description('Run scheduled synchronization immediately for connected Monobank accounts')]
class DispatchMonobankSyncs extends Command
{
    public function handle(MonobankSyncService $monobankSyncService): int
    {
        $syncedCount = 0;
        $failedCount = 0;

        Account::query()
            ->where('sync_source', 'monobank')
            ->whereNotNull('user_id')
            ->whereNotNull('sync_token')
            ->whereNotNull('external_account_id')
            ->orderBy('id')
            ->cursor()
            ->each(function (Account $account) use ($monobankSyncService, &$syncedCount, &$failedCount): void {
                $job = new SyncMonobankAccount($account->getKey());

                try {
                    $job->handle($monobankSyncService);
                    $syncedCount++;
                } catch (Throwable $exception) {
                    $job->failed($exception);
                    $failedCount++;
                }
            });

        $this->info("Synced {$syncedCount} Monobank account(s).".($failedCount > 0 ? " Failed: {$failedCount}." : ''));

        return self::SUCCESS;
    }
}

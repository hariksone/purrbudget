<?php

namespace App\Console\Commands;

use App\Jobs\SyncMonobankAccount;
use App\Models\Account;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('monobank:dispatch-syncs')]
#[Description('Queue scheduled synchronization for connected Monobank accounts')]
class DispatchMonobankSyncs extends Command
{
    public function handle(): int
    {
        $dispatchedCount = 0;

        Account::query()
            ->where('sync_source', 'monobank')
            ->whereNotNull('user_id')
            ->whereNotNull('sync_token')
            ->whereNotNull('external_account_id')
            ->orderBy('id')
            ->cursor()
            ->each(function (Account $account) use (&$dispatchedCount): void {
                SyncMonobankAccount::dispatch($account->getKey());
                $dispatchedCount++;
            });

        $this->info("Queued {$dispatchedCount} Monobank account syncs.");

        return self::SUCCESS;
    }
}

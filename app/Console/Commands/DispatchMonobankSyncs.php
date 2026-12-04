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
    private const MIN_SECONDS_BETWEEN_TOKEN_SYNCS = 65;

    public function handle(MonobankSyncService $monobankSyncService): int
    {
        $syncedCount = 0;
        $failedCount = 0;
        $skippedCount = 0;

        $accounts = Account::query()
            ->where('sync_source', 'monobank')
            ->where('is_archived', false)
            ->whereNotNull('user_id')
            ->whereNotNull('sync_token')
            ->whereNotNull('external_account_id')
            ->orderByRaw('CASE WHEN last_synced_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('last_synced_at')
            ->orderBy('id')
            ->get();

        $recentlySyncedTokens = [];
        $cooldownThreshold = now()->subSeconds(self::MIN_SECONDS_BETWEEN_TOKEN_SYNCS);

        foreach ($accounts as $account) {
            $tokenHash = hash('sha256', (string) $account->sync_token);

            if ($account->last_synced_at !== null && $account->last_synced_at->greaterThan($cooldownThreshold)) {
                $recentlySyncedTokens[$tokenHash] = true;
            }
        }

        $processedTokens = [];

        foreach ($accounts as $account) {
            $tokenHash = hash('sha256', (string) $account->sync_token);

            if (isset($recentlySyncedTokens[$tokenHash]) || isset($processedTokens[$tokenHash])) {
                $skippedCount++;

                continue;
            }

            $processedTokens[$tokenHash] = true;
            $job = new SyncMonobankAccount($account->getKey());

            try {
                $job->handle($monobankSyncService);
                $syncedCount++;
            } catch (Throwable $exception) {
                $job->failed($exception);
                $failedCount++;
            }
        }

        $summary = "Synced {$syncedCount} Monobank account(s).";

        if ($failedCount > 0) {
            $summary .= " Failed: {$failedCount}.";
        }

        if ($skippedCount > 0) {
            $summary .= " Skipped (rate-limit): {$skippedCount}.";
        }

        $this->info($summary);

        return self::SUCCESS;
    }
}

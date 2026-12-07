<?php

namespace App\Console\Commands;

use App\Jobs\SyncMonobankAccount;
use App\Models\Account;
use App\Models\SavingsGoal;
use App\Services\Monobank\MonobankSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

#[Signature('monobank:dispatch-syncs')]
#[Description('Run scheduled synchronization immediately for connected Monobank accounts and jars')]
class DispatchMonobankSyncs extends Command
{
    private const MIN_SECONDS_BETWEEN_TOKEN_SYNCS = 65;

    public function handle(MonobankSyncService $monobankSyncService): int
    {
        $syncedCount = 0;
        $failedCount = 0;
        $skippedCount = 0;
        $syncedJarsCount = 0;
        $failedJarsCount = 0;
        $skippedJarsCount = 0;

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

        $jars = SavingsGoal::query()
            ->where('external_source', 'monobank_jar')
            ->whereNotNull('user_id')
            ->whereNotNull('sync_token')
            ->whereNotNull('external_id')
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

        foreach ($jars as $jar) {
            $tokenHash = hash('sha256', (string) $jar->sync_token);

            if ($jar->last_synced_at !== null && $jar->last_synced_at->greaterThan($cooldownThreshold)) {
                $recentlySyncedTokens[$tokenHash] = true;
            }
        }

        /** @var list<array{kind: string, token_hash: string, sort_key: array{0: int, 1: int, 2: int, 3: int}, account?: Account, token?: string, goals?: Collection<int, SavingsGoal>}> $candidates */
        $candidates = [];

        foreach ($accounts as $account) {
            $candidates[] = [
                'kind' => 'account',
                'token_hash' => hash('sha256', (string) $account->sync_token),
                'sort_key' => [
                    $account->last_synced_at === null ? 0 : 1,
                    $account->last_synced_at?->timestamp ?? 0,
                    0,
                    (int) $account->getKey(),
                ],
                'account' => $account,
            ];
        }

        /** @var Collection<string, Collection<int, SavingsGoal>> $jarsByTokenHash */
        $jarsByTokenHash = $jars->groupBy(fn (SavingsGoal $jar): string => hash('sha256', (string) $jar->sync_token));

        foreach ($jarsByTokenHash as $tokenHash => $tokenJars) {
            /** @var SavingsGoal $oldestJar */
            $oldestJar = $tokenJars->first();

            $candidates[] = [
                'kind' => 'jars',
                'token_hash' => (string) $tokenHash,
                'sort_key' => [
                    $oldestJar->last_synced_at === null ? 0 : 1,
                    $oldestJar->last_synced_at?->timestamp ?? 0,
                    1,
                    (int) $oldestJar->getKey(),
                ],
                'token' => (string) $oldestJar->sync_token,
                'goals' => $tokenJars->values(),
            ];
        }

        usort($candidates, static fn (array $left, array $right): int => $left['sort_key'] <=> $right['sort_key']);

        $processedTokens = [];

        foreach ($candidates as $candidate) {
            $tokenHash = $candidate['token_hash'];

            if (isset($recentlySyncedTokens[$tokenHash]) || isset($processedTokens[$tokenHash])) {
                if ($candidate['kind'] === 'account') {
                    $skippedCount++;
                } else {
                    $skippedJarsCount += $candidate['goals']->count();
                }

                continue;
            }

            $processedTokens[$tokenHash] = true;

            if ($candidate['kind'] === 'account') {
                /** @var Account $account */
                $account = $candidate['account'];
                $job = new SyncMonobankAccount($account->getKey());

                try {
                    $job->handle($monobankSyncService);
                    $syncedCount++;
                } catch (Throwable $exception) {
                    $job->failed($exception);
                    $failedCount++;
                }

                continue;
            }

            /** @var Collection<int, SavingsGoal> $tokenJars */
            $tokenJars = $candidate['goals'];

            try {
                $syncedJarsCount += $monobankSyncService->syncJarsByToken((string) $candidate['token'], $tokenJars);
            } catch (Throwable $exception) {
                report($exception);
                $failedJarsCount += $tokenJars->count();
            }
        }

        $summary = "Synced {$syncedCount} Monobank account(s).";

        if ($failedCount > 0) {
            $summary .= " Failed: {$failedCount}.";
        }

        if ($skippedCount > 0) {
            $summary .= " Skipped (rate-limit): {$skippedCount}.";
        }

        if ($jars->isNotEmpty()) {
            $summary .= " Synced {$syncedJarsCount} Monobank jar(s).";

            if ($failedJarsCount > 0) {
                $summary .= " Jar failures: {$failedJarsCount}.";
            }

            if ($skippedJarsCount > 0) {
                $summary .= " Jars skipped (rate-limit): {$skippedJarsCount}.";
            }
        }

        $this->info($summary);

        return self::SUCCESS;
    }
}

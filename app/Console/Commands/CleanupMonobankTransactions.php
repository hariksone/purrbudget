<?php

namespace App\Console\Commands;

use App\Services\Monobank\MonobankSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('monobank:cleanup-transactions {--dry-run : Preview changes without modifying the database}')]
#[Description('Pair existing Monobank internal/family transfers, exclude technical migrations/jar payouts from analytics, and re-categorize generic entries')]
class CleanupMonobankTransactions extends Command
{
    public function handle(MonobankSyncService $monobankSyncService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $stats = $monobankSyncService->cleanupExistingTransactions($dryRun);
        $prefix = $dryRun ? '[Dry run] ' : '';

        $message = "{$prefix}Paired transfers: {$stats['paired']}. Excluded from analytics: {$stats['excluded']}. Re-categorized: {$stats['recategorized']}.";

        if ($stats['repaired_payloads'] > 0) {
            $message .= " Repaired payloads: {$stats['repaired_payloads']}.";
        }

        $this->info($message);

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\Recurring\RecurringTransactionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('recurring:process-due')]
#[Description('Create transactions for due automatic recurring payments and subscriptions')]
class ProcessRecurringTransactions extends Command
{
    public function handle(RecurringTransactionService $recurringTransactionService): int
    {
        $processedCount = $recurringTransactionService->processDueAutomaticTransactions();

        $this->info("Processed {$processedCount} due recurring transactions.");

        return self::SUCCESS;
    }
}

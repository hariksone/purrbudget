<?php

namespace App\Console\Commands;

use App\Services\Currency\CurrencyExchangeService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('currency:sync-rates')]
#[Description('Fetch and store latest currency exchange rates from Monobank public API')]
class SyncExchangeRates extends Command
{
    public function handle(CurrencyExchangeService $currencyExchangeService): int
    {
        $count = $currencyExchangeService->syncFromMonobank();

        $this->info("Synchronized {$count} exchange rates.");

        return self::SUCCESS;
    }
}

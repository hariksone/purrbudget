<?php

namespace App\Console\Commands;

use App\Services\Reports\NotificationDispatchService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('reports:send-scheduled')]
#[Description('Send scheduled weekly and monthly budget summary reports via email and Telegram')]
class SendScheduledReports extends Command
{
    public function handle(NotificationDispatchService $notificationDispatchService): int
    {
        $sentCount = $notificationDispatchService->dispatchScheduledReports();

        $this->info("Sent scheduled reports to {$sentCount} users.");

        return self::SUCCESS;
    }
}

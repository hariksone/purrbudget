<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('telegram:poll {--once : Process pending updates once and exit}')]
#[Description('Long-poll Telegram Bot API updates locally without requiring a public webhook URL')]
class PollTelegramUpdates extends Command
{
    public function handle(TelegramClient $telegramClient, TelegramBotService $telegramBotService): int
    {
        if (! $telegramClient->isConfigured()) {
            $this->error('TELEGRAM_BOT_TOKEN is not configured.');

            return self::FAILURE;
        }

        $telegramClient->deleteWebhook(dropPendingUpdates: false);

        if ($this->option('once')) {
            $processed = $telegramBotService->pollUpdates(timeout: 0);
            $this->info("Processed {$processed} Telegram updates.");

            return self::SUCCESS;
        }

        $this->info('Listening for Telegram updates via long polling... Press Ctrl+C to stop.');

        while (true) {
            try {
                $processed = $telegramBotService->pollUpdates(timeout: 25);

                if ($processed > 0) {
                    $this->line('['.now()->format('H:i:s')."] Processed {$processed} Telegram update(s).");
                }
            } catch (Throwable $exception) {
                $this->warn('Polling error: '.$exception->getMessage());
                sleep(3);
            }
        }
    }
}

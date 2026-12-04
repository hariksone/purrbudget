<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('telegram:set-webhook {url? : Optional webhook URL, defaults to route webhooks.telegram}')]
#[Description('Register the PurrBudget webhook URL with the Telegram Bot API')]
class SetTelegramWebhook extends Command
{
    public function handle(TelegramClient $telegramClient): int
    {
        $url = (string) ($this->argument('url') ?: route('webhooks.telegram'));
        $secret = config('services.telegram.webhook_secret');

        $telegramClient->setWebhook($url, is_string($secret) ? $secret : null);

        $this->info("Telegram webhook registered at {$url}.");

        return self::SUCCESS;
    }
}

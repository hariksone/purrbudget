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

        $telegramClient->setMyCommands([
            ['command' => 'balance', 'description' => 'Account balances'],
            ['command' => 'budgets', 'description' => 'Monthly budgets'],
            ['command' => 'goals', 'description' => 'Savings goals'],
            ['command' => 'last', 'description' => 'Recent transactions'],
            ['command' => 'report', 'description' => 'Financial report'],
            ['command' => 'help', 'description' => 'Quick logging & commands'],
        ]);

        $telegramClient->setMyCommands([
            ['command' => 'balance', 'description' => 'Баланс рахунків'],
            ['command' => 'budgets', 'description' => 'Бюджети на місяць'],
            ['command' => 'goals', 'description' => 'Цілі накопичень'],
            ['command' => 'last', 'description' => 'Останні транзакції'],
            ['command' => 'report', 'description' => 'Фінансовий звіт'],
            ['command' => 'help', 'description' => 'Швидкий запис і команди'],
        ], languageCode: 'uk');

        $this->info("Telegram webhook registered at {$url}.");

        return self::SUCCESS;
    }
}

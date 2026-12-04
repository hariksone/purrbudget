<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Http;

class TelegramClient
{
    public function isConfigured(): bool
    {
        return filled(config('services.telegram.bot_token'));
    }

    public function sendMessage(string|int $chatId, string $text, string $parseMode = 'HTML'): bool
    {
        $token = config('services.telegram.bot_token');

        if (blank($token)) {
            return false;
        }

        $response = Http::baseUrl($this->baseUrl((string) $token))
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->post('/sendMessage', [
                'chat_id' => (string) $chatId,
                'text' => $text,
                'parse_mode' => $parseMode,
                'disable_web_page_preview' => true,
            ]);

        return $response->successful();
    }

    /**
     * @return array<string, mixed>
     */
    public function setWebhook(string $url, ?string $secretToken = null): array
    {
        $token = config('services.telegram.bot_token');

        if (blank($token)) {
            throw new \RuntimeException('TELEGRAM_BOT_TOKEN is not configured.');
        }

        $payload = [
            'url' => $url,
            'allowed_updates' => ['message'],
        ];

        if (filled($secretToken)) {
            $payload['secret_token'] = $secretToken;
        }

        return Http::baseUrl($this->baseUrl((string) $token))
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->post('/setWebhook', $payload)
            ->throw()
            ->json();
    }

    private function baseUrl(string $token): string
    {
        $apiUrl = rtrim((string) config('services.telegram.api_url', 'https://api.telegram.org'), '/');

        return "{$apiUrl}/bot{$token}";
    }
}

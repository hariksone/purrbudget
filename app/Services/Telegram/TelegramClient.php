<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Http;

class TelegramClient
{
    public function isConfigured(): bool
    {
        return filled(config('services.telegram.bot_token'));
    }

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     */
    public function sendMessage(
        string|int $chatId,
        string $text,
        string $parseMode = 'HTML',
        ?array $replyMarkup = null,
    ): bool {
        $token = config('services.telegram.bot_token');

        if (blank($token)) {
            return false;
        }

        $payload = [
            'chat_id' => (string) $chatId,
            'text' => $text,
            'parse_mode' => $parseMode,
            'disable_web_page_preview' => true,
        ];

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        $response = Http::baseUrl($this->baseUrl((string) $token))
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->post('/sendMessage', $payload);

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

    /**
     * @return array<string, mixed>
     */
    public function deleteWebhook(bool $dropPendingUpdates = false): array
    {
        $token = config('services.telegram.bot_token');

        if (blank($token)) {
            throw new \RuntimeException('TELEGRAM_BOT_TOKEN is not configured.');
        }

        return Http::baseUrl($this->baseUrl((string) $token))
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->post('/deleteWebhook', [
                'drop_pending_updates' => $dropPendingUpdates,
            ])
            ->throw()
            ->json();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getUpdates(?int $offset = null, int $timeout = 0): array
    {
        $token = config('services.telegram.bot_token');

        if (blank($token)) {
            return [];
        }

        $payload = [
            'timeout' => max(0, $timeout),
            'allowed_updates' => ['message'],
        ];

        if ($offset !== null) {
            $payload['offset'] = $offset;
        }

        $response = Http::baseUrl($this->baseUrl((string) $token))
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(max(15, $timeout + 10))
            ->post('/getUpdates', $payload)
            ->throw()
            ->json();

        return is_array($response['result'] ?? null) ? $response['result'] : [];
    }

    private function baseUrl(string $token): string
    {
        $apiUrl = rtrim((string) config('services.telegram.api_url', 'https://api.telegram.org'), '/');

        return "{$apiUrl}/bot{$token}";
    }
}

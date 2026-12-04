<?php

namespace App\Services\Telegram;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class TelegramAuthService
{
    private const MAX_AUTH_AGE_SECONDS = 86400;

    /**
     * @var list<string>
     */
    private const ALLOWED_FIELDS = [
        'auth_date',
        'first_name',
        'id',
        'last_name',
        'photo_url',
        'username',
    ];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifyPayload(array $payload): bool
    {
        $botToken = (string) config('services.telegram.bot_token');

        if ($botToken === '') {
            return false;
        }

        $hash = $payload['hash'] ?? null;
        $telegramId = $payload['id'] ?? null;
        $authDate = $payload['auth_date'] ?? null;

        if (! is_string($hash) || $hash === '' || ! is_numeric($telegramId) || ! is_numeric($authDate)) {
            return false;
        }

        if (abs(now()->timestamp - (int) $authDate) > self::MAX_AUTH_AGE_SECONDS) {
            return false;
        }

        $checkData = [];

        foreach (self::ALLOWED_FIELDS as $field) {
            if (! array_key_exists($field, $payload) || $payload[$field] === null || $payload[$field] === '') {
                continue;
            }

            $checkData[$field] = (string) $payload[$field];
        }

        ksort($checkData);

        $dataCheckString = collect($checkData)
            ->map(fn (string $value, string $key): string => "{$key}={$value}")
            ->implode("\n");

        $secretKey = hash('sha256', $botToken, true);
        $expectedHash = hash_hmac('sha256', $dataCheckString, $secretKey);

        return hash_equals($expectedHash, strtolower($hash));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function authenticateOrRegister(array $payload): User
    {
        $telegramId = (string) $payload['id'];
        $username = filled($payload['username'] ?? null) ? ltrim((string) $payload['username'], '@') : null;

        $existingUser = User::query()
            ->where('telegram_id', $telegramId)
            ->first();

        if ($existingUser instanceof User) {
            $existingUser->forceFill([
                'telegram_username' => $username,
                'telegram_chat_id' => $existingUser->telegram_chat_id ?: $telegramId,
                'telegram_linked_at' => $existingUser->telegram_linked_at ?? now(),
            ])->save();

            return $existingUser;
        }

        $fullName = trim(implode(' ', array_filter([
            $payload['first_name'] ?? null,
            $payload['last_name'] ?? null,
        ])));

        if ($fullName === '') {
            $fullName = $username !== null ? "@{$username}" : "Telegram User {$telegramId}";
        }

        return User::query()->create([
            'name' => $fullName,
            'email' => "tg_{$telegramId}@telegram.purrbudget.local",
            'password' => Str::password(32),
            'base_currency' => 'UAH',
            'telegram_id' => $telegramId,
            'telegram_username' => $username,
            'telegram_chat_id' => $telegramId,
            'telegram_linked_at' => now(),
            'telegram_reports_enabled' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function linkToUser(User $user, array $payload): bool
    {
        $telegramId = (string) $payload['id'];
        $username = filled($payload['username'] ?? null) ? ltrim((string) $payload['username'], '@') : null;
        $chatId = isset($payload['chat_id']) && filled($payload['chat_id'])
            ? (string) $payload['chat_id']
            : $telegramId;

        $isTaken = User::query()
            ->where('telegram_id', $telegramId)
            ->whereKeyNot($user->getKey())
            ->exists();

        if ($isTaken) {
            return false;
        }

        $user->forceFill([
            'telegram_id' => $telegramId,
            'telegram_username' => $username,
            'telegram_chat_id' => $chatId,
            'telegram_linked_at' => now(),
        ])->save();

        return true;
    }

    public function createDeepLinkUrl(User $user): ?string
    {
        $botUsername = ltrim(trim((string) config('services.telegram.bot_username')), '@');

        if ($botUsername === '') {
            return null;
        }

        $token = Str::random(32);
        Cache::put($this->deepLinkCacheKey($token), $user->getKey(), now()->addMinutes(15));

        return "https://t.me/{$botUsername}?start=link_{$token}";
    }

    public function consumeDeepLinkToken(string $token): ?User
    {
        $userId = Cache::pull($this->deepLinkCacheKey($token));

        if (! is_numeric($userId)) {
            return null;
        }

        return User::query()->find((int) $userId);
    }

    private function deepLinkCacheKey(string $token): string
    {
        return "telegram:link:{$token}";
    }
}

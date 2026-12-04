<?php

namespace App\Services\Telegram;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class TelegramAuthService
{
    private const LOGIN_TTL_MINUTES = 10;

    private const LINK_TTL_MINUTES = 15;

    /**
     * @return array{token: string, verifier: string, url: string}|null
     */
    public function createLoginChallenge(?string $locale = null): ?array
    {
        $botUsername = $this->botUsername();

        if ($botUsername === '') {
            return null;
        }

        $token = Str::random(32);
        $verifier = Str::random(32);

        Cache::put($this->loginCacheKey($token), [
            'status' => 'pending',
            'verifier_hash' => hash('sha256', $verifier),
            'user_id' => null,
            'locale' => User::normalizeLocale($locale),
        ], now()->addMinutes(self::LOGIN_TTL_MINUTES));

        return [
            'token' => $token,
            'verifier' => $verifier,
            'url' => "https://t.me/{$botUsername}?start=login_{$token}",
        ];
    }

    public function hasPendingLoginChallenge(string $token): bool
    {
        $entry = Cache::get($this->loginCacheKey($token));

        return is_array($entry) && ($entry['status'] ?? null) === 'pending';
    }

    public function loginChallengeLocale(string $token): ?string
    {
        $entry = Cache::get($this->loginCacheKey($token));

        if (! is_array($entry)) {
            return null;
        }

        return User::normalizeLocale(isset($entry['locale']) ? (string) $entry['locale'] : null);
    }

    public function findRegisteredUserByTelegramId(string $telegramId): ?User
    {
        return User::query()
            ->where('telegram_id', $telegramId)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function storePendingPhoneRegistration(string $telegramId, array $context): void
    {
        Cache::put(
            $this->pendingContactCacheKey($telegramId),
            $context,
            now()->addMinutes(self::LOGIN_TTL_MINUTES),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function pullPendingPhoneRegistration(string $telegramId): ?array
    {
        $context = Cache::pull($this->pendingContactCacheKey($telegramId));

        return is_array($context) ? $context : null;
    }

    public function pendingPhoneRegistrationLocale(string $telegramId): ?string
    {
        $context = Cache::get($this->pendingContactCacheKey($telegramId));

        if (! is_array($context)) {
            return null;
        }

        return User::normalizeLocale(isset($context['locale']) ? (string) $context['locale'] : null);
    }

    public function normalizePhone(?string $phone): ?string
    {
        if (blank($phone)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);

        if (! is_string($digits) || $digits === '') {
            return null;
        }

        return '+'.$digits;
    }

    /**
     * @param  array<string, mixed>  $telegramUser
     */
    public function approveLoginToken(string $token, array $telegramUser): ?User
    {
        $cacheKey = $this->loginCacheKey($token);
        $entry = Cache::get($cacheKey);

        if (! is_array($entry) || ($entry['status'] ?? null) !== 'pending') {
            return null;
        }

        $user = $this->authenticateOrRegister($telegramUser);

        Cache::put($cacheKey, [
            'status' => 'approved',
            'verifier_hash' => $entry['verifier_hash'] ?? '',
            'user_id' => $user->getKey(),
        ], now()->addMinutes(5));

        return $user;
    }

    /**
     * @return array{status: string, user: ?User}
     */
    public function checkLoginChallenge(string $token, string $verifier): array
    {
        $cacheKey = $this->loginCacheKey($token);
        $entry = Cache::get($cacheKey);

        if (! is_array($entry)) {
            return ['status' => 'expired', 'user' => null];
        }

        if (! hash_equals((string) ($entry['verifier_hash'] ?? ''), hash('sha256', $verifier))) {
            return ['status' => 'expired', 'user' => null];
        }

        if (($entry['status'] ?? null) === 'pending') {
            return ['status' => 'pending', 'user' => null];
        }

        if (($entry['status'] ?? null) === 'approved' && is_numeric($entry['user_id'] ?? null)) {
            Cache::forget($cacheKey);
            $user = User::query()->find((int) $entry['user_id']);

            if ($user instanceof User) {
                return ['status' => 'approved', 'user' => $user];
            }
        }

        Cache::forget($cacheKey);

        return ['status' => 'expired', 'user' => null];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function authenticateOrRegister(array $payload): User
    {
        $telegramId = (string) $payload['id'];
        $username = filled($payload['username'] ?? null) ? ltrim((string) $payload['username'], '@') : null;
        $chatId = isset($payload['chat_id']) && filled($payload['chat_id'])
            ? (string) $payload['chat_id']
            : $telegramId;
        $phone = $this->normalizePhone(isset($payload['phone']) ? (string) $payload['phone'] : null);

        $existingUser = $this->findRegisteredUserByTelegramId($telegramId);

        if ($existingUser instanceof User) {
            $attributes = [
                'telegram_username' => $username,
                'telegram_chat_id' => $chatId,
                'telegram_linked_at' => $existingUser->telegram_linked_at ?? now(),
            ];

            if ($phone !== null && blank($existingUser->phone)) {
                $phoneTaken = User::query()
                    ->where('phone', $phone)
                    ->whereKeyNot($existingUser->getKey())
                    ->exists();

                if (! $phoneTaken) {
                    $attributes['phone'] = $phone;
                }
            }

            $existingUser->forceFill($attributes)->save();

            return $existingUser;
        }

        if ($phone !== null) {
            $userByPhone = User::query()
                ->where('phone', $phone)
                ->whereNull('telegram_id')
                ->first();

            if ($userByPhone instanceof User) {
                $userByPhone->forceFill([
                    'telegram_id' => $telegramId,
                    'telegram_username' => $username,
                    'telegram_chat_id' => $chatId,
                    'telegram_linked_at' => now(),
                ])->save();

                return $userByPhone;
            }
        }

        $fullName = trim(implode(' ', array_filter([
            $payload['first_name'] ?? null,
            $payload['last_name'] ?? null,
        ])));

        if ($fullName === '') {
            $fullName = $username !== null ? "@{$username}" : "Telegram User {$telegramId}";
        }

        $phoneAvailable = $phone !== null && ! User::query()->where('phone', $phone)->exists();
        $locale = User::normalizeLocale(isset($payload['locale']) ? (string) $payload['locale'] : null)
            ?? User::normalizeLocale((string) config('app.locale', 'uk'))
            ?? 'uk';

        return User::query()->create([
            'name' => $fullName,
            'email' => "tg_{$telegramId}@telegram.purrbudget.local",
            'locale' => $locale,
            'timezone' => User::DEFAULT_TIMEZONE,
            'phone' => $phoneAvailable ? $phone : null,
            'password' => Str::password(32),
            'has_password' => false,
            'base_currency' => 'UAH',
            'telegram_id' => $telegramId,
            'telegram_username' => $username,
            'telegram_chat_id' => $chatId,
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
        $botUsername = $this->botUsername();

        if ($botUsername === '') {
            return null;
        }

        $token = Str::random(32);
        Cache::put($this->deepLinkCacheKey($token), $user->getKey(), now()->addMinutes(self::LINK_TTL_MINUTES));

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

    private function botUsername(): string
    {
        return ltrim(trim((string) config('services.telegram.bot_username')), '@');
    }

    private function loginCacheKey(string $token): string
    {
        return "telegram:login:{$token}";
    }

    private function pendingContactCacheKey(string $telegramId): string
    {
        return "telegram:pending-contact:{$telegramId}";
    }

    private function deepLinkCacheKey(string $token): string
    {
        return "telegram:link:{$token}";
    }
}

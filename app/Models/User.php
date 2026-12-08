<?php

namespace App\Models;

use App\Services\Categories\UserCategoryService;
use Database\Factories\UserFactory;
use DateTimeImmutable;
use DateTimeZone;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

#[Fillable([
    'name',
    'email',
    'locale',
    'timezone',
    'phone',
    'password',
    'has_password',
    'base_currency',
    'telegram_id',
    'telegram_username',
    'telegram_chat_id',
    'telegram_linked_at',
    'telegram_default_account_id',
    'email_reports_enabled',
    'telegram_reports_enabled',
    'report_frequency',
    'report_send_time',
    'daily_report_enabled',
    'daily_report_send_time',
    'notify_budget_alerts',
    'notify_monobank_failures',
    'notify_monobank_transactions',
    'last_report_sent_at',
    'last_daily_report_sent_at',
])]
#[Hidden(['password', 'remember_token', 'monobank_webhook_token'])]
class User extends Authenticatable implements FilamentUser, HasLocalePreference, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable;

    public const DEFAULT_TIMEZONE = 'Europe/Kyiv';

    public const DEFAULT_REPORT_SEND_TIME = '09:00';

    public const DEFAULT_DAILY_REPORT_SEND_TIME = '21:00';

    /**
     * @return array<string, string>
     */
    public static function supportedLocales(): array
    {
        return [
            'uk' => 'Українська',
            'en' => 'English',
        ];
    }

    public static function normalizeLocale(?string $locale): ?string
    {
        $normalized = strtolower(substr(trim((string) $locale), 0, 2));

        return array_key_exists($normalized, self::supportedLocales())
            ? $normalized
            : null;
    }

    /**
     * @return array<string, string>
     */
    public static function supportedTimezones(): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $identifiers = DateTimeZone::listIdentifiers();

        usort($identifiers, static function (string $a, string $b): int {
            if ($a === self::DEFAULT_TIMEZONE) {
                return -1;
            }

            if ($b === self::DEFAULT_TIMEZONE) {
                return 1;
            }

            return strcmp($a, $b);
        });

        $options = [];

        foreach ($identifiers as $identifier) {
            $offsetSeconds = (new DateTimeZone($identifier))->getOffset($now);
            $sign = $offsetSeconds >= 0 ? '+' : '-';
            $absSeconds = abs($offsetSeconds);
            $hours = intdiv($absSeconds, 3600);
            $minutes = intdiv($absSeconds % 3600, 60);
            $offsetLabel = sprintf('UTC%s%02d:%02d', $sign, $hours, $minutes);

            $options[$identifier] = "{$identifier} ({$offsetLabel})";
        }

        return $options;
    }

    public static function normalizeTimezone(?string $timezone): ?string
    {
        $normalized = trim((string) $timezone);

        if ($normalized === '') {
            return null;
        }

        if ($normalized === 'Europe/Kiev') {
            $normalized = self::DEFAULT_TIMEZONE;
        }

        return in_array($normalized, DateTimeZone::listIdentifiers(), true)
            ? $normalized
            : null;
    }

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            if ($user->has_password === null && ! $user->hasDeliverableEmail()) {
                $user->has_password = false;
            }
        });

        static::created(function (User $user): void {
            app(UserCategoryService::class)->ensureDefaultCategories($user);
        });
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function categoryRules(): HasMany
    {
        return $this->hasMany(CategoryRule::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function budgets(): HasMany
    {
        return $this->hasMany(Budget::class);
    }

    public function recurringTransactions(): HasMany
    {
        return $this->hasMany(RecurringTransaction::class);
    }

    public function savingsGoals(): HasMany
    {
        return $this->hasMany(SavingsGoal::class);
    }

    public function mcpTokens(): HasMany
    {
        return $this->hasMany(McpToken::class);
    }

    public function mcpOAuthClients(): HasMany
    {
        return $this->hasMany(McpOAuthClient::class);
    }

    public function familyMembership(): HasOne
    {
        return $this->hasOne(FamilyMember::class);
    }

    public function telegramDefaultAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'telegram_default_account_id');
    }

    public function hasTelegramLinked(): bool
    {
        return filled($this->telegram_id) && filled($this->telegram_chat_id);
    }

    public function ensureMonobankWebhookToken(): string
    {
        if (filled($this->monobank_webhook_token)) {
            return (string) $this->monobank_webhook_token;
        }

        $token = Str::random(48);

        $this->forceFill([
            'monobank_webhook_token' => $token,
        ])->saveQuietly();

        return $token;
    }

    public function hasDeliverableEmail(): bool
    {
        return filled($this->email) && ! str_ends_with(strtolower((string) $this->email), '@telegram.purrbudget.local');
    }

    public function hasPassword(): bool
    {
        return (bool) ($this->has_password ?? $this->hasDeliverableEmail());
    }

    public function preferredBaseCurrency(): string
    {
        return strtoupper(trim((string) ($this->base_currency ?? 'UAH'))) ?: 'UAH';
    }

    public function preferredLocale(): string
    {
        return self::normalizeLocale($this->locale)
            ?? self::normalizeLocale((string) config('app.locale', 'uk'))
            ?? 'uk';
    }

    public function preferredTimezone(): string
    {
        return self::normalizeTimezone($this->timezone) ?? self::DEFAULT_TIMEZONE;
    }

    public static function normalizeReportSendTime(?string $time): ?string
    {
        $trimmed = trim((string) $time);

        if (! preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $trimmed, $matches)) {
            return null;
        }

        return "{$matches[1]}:{$matches[2]}";
    }

    public function preferredReportSendTime(): string
    {
        return self::normalizeReportSendTime($this->report_send_time) ?? self::DEFAULT_REPORT_SEND_TIME;
    }

    public function preferredDailyReportSendTime(): string
    {
        return self::normalizeReportSendTime($this->daily_report_send_time) ?? self::DEFAULT_DAILY_REPORT_SEND_TIME;
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'has_password' => 'boolean',
            'telegram_linked_at' => 'datetime',
            'email_reports_enabled' => 'boolean',
            'telegram_reports_enabled' => 'boolean',
            'daily_report_enabled' => 'boolean',
            'notify_budget_alerts' => 'boolean',
            'notify_monobank_failures' => 'boolean',
            'notify_monobank_transactions' => 'boolean',
            'last_report_sent_at' => 'datetime',
            'last_daily_report_sent_at' => 'datetime',
        ];
    }
}

<?php

namespace App\Models;

use App\Services\Categories\UserCategoryService;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

#[Fillable([
    'name',
    'email',
    'phone',
    'password',
    'base_currency',
    'telegram_id',
    'telegram_username',
    'telegram_chat_id',
    'telegram_linked_at',
    'telegram_default_account_id',
    'email_reports_enabled',
    'telegram_reports_enabled',
    'report_frequency',
    'notify_budget_alerts',
    'notify_monobank_failures',
    'last_report_sent_at',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable;

    protected static function booted(): void
    {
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

    public function hasDeliverableEmail(): bool
    {
        return filled($this->email) && ! str_ends_with(strtolower((string) $this->email), '@telegram.purrbudget.local');
    }

    public function preferredBaseCurrency(): string
    {
        return strtoupper(trim((string) ($this->base_currency ?? 'UAH'))) ?: 'UAH';
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'telegram_linked_at' => 'datetime',
            'email_reports_enabled' => 'boolean',
            'telegram_reports_enabled' => 'boolean',
            'notify_budget_alerts' => 'boolean',
            'notify_monobank_failures' => 'boolean',
            'last_report_sent_at' => 'datetime',
        ];
    }
}

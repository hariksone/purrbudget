<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use App\Services\Reports\NotificationDispatchService;
use App\Services\Telegram\TelegramAuthService;
use App\Services\Users\DeleteUserAccountService;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Prunacatalin\FilamentLocaleSwitcher\LocaleResolver;
use Prunacatalin\FilamentLocaleSwitcher\LocaleSwitchPlugin;

class EditProfile extends BaseEditProfile
{
    private ?string $previousLocale = null;

    private bool $localeChanged = false;

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getNameFormComponent(),
                $this->getEmailFormComponent(),
                TextInput::make('phone')
                    ->label(__('budget.profile.phone'))
                    ->tel()
                    ->maxLength(32)
                    ->unique(ignoreRecord: true),
                Select::make('locale')
                    ->label(__('budget.profile.language'))
                    ->helperText(__('budget.profile.language_help'))
                    ->options(User::supportedLocales())
                    ->formatStateUsing(fn (?string $state): string => User::normalizeLocale($state)
                        ?? User::normalizeLocale(app()->getLocale())
                        ?? 'uk')
                    ->default(fn (): string => User::normalizeLocale(app()->getLocale()) ?? 'uk')
                    ->in(array_keys(User::supportedLocales()))
                    ->required(),
                Select::make('timezone')
                    ->label(__('budget.profile.timezone'))
                    ->helperText(__('budget.profile.timezone_help'))
                    ->options(fn (): array => User::supportedTimezones())
                    ->formatStateUsing(fn (?string $state): string => User::normalizeTimezone($state) ?? User::DEFAULT_TIMEZONE)
                    ->default(User::DEFAULT_TIMEZONE)
                    ->in(DateTimeZone::listIdentifiers())
                    ->searchable()
                    ->required(),
                Select::make('base_currency')
                    ->label(__('budget.profile.base_currency'))
                    ->helperText(__('budget.profile.base_currency_help'))
                    ->options(CurrencyExchangeService::supportedBaseCurrencies())
                    ->default('UAH')
                    ->in(array_keys(CurrencyExchangeService::supportedBaseCurrencies()))
                    ->required(),
                $this->getPasswordFormComponent(),
                $this->getPasswordConfirmationFormComponent(),
                $this->getCurrentPasswordFormComponent(),
                Section::make(__('budget.profile.notifications_section'))
                    ->description(__('budget.profile.notifications_section_help'))
                    ->schema([
                        Placeholder::make('telegram_status')
                            ->label(__('budget.telegram.connection_status'))
                            ->content(function (): string {
                                $user = $this->getUser();

                                if (! $user instanceof User || ! $user->hasTelegramLinked()) {
                                    return __('budget.telegram.status_not_connected');
                                }

                                $identity = filled($user->telegram_username)
                                    ? "@{$user->telegram_username}"
                                    : "#{$user->telegram_id}";

                                return __('budget.telegram.status_connected', ['identity' => $identity]);
                            }),
                        Select::make('telegram_default_account_id')
                            ->label(__('budget.telegram.default_account'))
                            ->helperText(__('budget.telegram.default_account_help'))
                            ->options(fn (): array => app(FamilyAccessService::class)
                                ->writableAccountsQuery(auth()->id())
                                ->where('accounts.is_archived', false)
                                ->orderBy('accounts.name')
                                ->pluck('accounts.name', 'accounts.id')
                                ->all())
                            ->rule(fn (): In => Rule::in(
                                app(FamilyAccessService::class)
                                    ->writableAccountsQuery(auth()->id())
                                    ->pluck('accounts.id')
                                    ->all(),
                            ))
                            ->searchable()
                            ->preload(),
                        Select::make('report_frequency')
                            ->label(__('budget.reports.frequency'))
                            ->options([
                                'none' => __('budget.reports.frequencies.none'),
                                'weekly' => __('budget.reports.frequencies.weekly'),
                                'monthly' => __('budget.reports.frequencies.monthly'),
                            ])
                            ->formatStateUsing(fn (?string $state): string => in_array($state, ['none', 'weekly', 'monthly'], true) ? $state : 'weekly')
                            ->default('weekly')
                            ->in(['none', 'weekly', 'monthly'])
                            ->live()
                            ->required(),
                        TextInput::make('report_send_time')
                            ->label(__('budget.reports.send_time'))
                            ->helperText(__('budget.reports.send_time_help'))
                            ->type('time')
                            ->formatStateUsing(fn (?string $state): string => User::normalizeReportSendTime($state) ?? User::DEFAULT_REPORT_SEND_TIME)
                            ->default(User::DEFAULT_REPORT_SEND_TIME)
                            ->rule('date_format:H:i')
                            ->visible(fn (Get $get): bool => ($get('report_frequency') ?? 'weekly') !== 'none')
                            ->required(fn (Get $get): bool => ($get('report_frequency') ?? 'weekly') !== 'none'),
                        Toggle::make('daily_report_enabled')
                            ->label(__('budget.reports.daily_enabled'))
                            ->live(),
                        TextInput::make('daily_report_send_time')
                            ->label(__('budget.reports.daily_send_time'))
                            ->helperText(__('budget.reports.daily_send_time_help'))
                            ->type('time')
                            ->formatStateUsing(fn (?string $state): string => User::normalizeReportSendTime($state) ?? User::DEFAULT_DAILY_REPORT_SEND_TIME)
                            ->default(User::DEFAULT_DAILY_REPORT_SEND_TIME)
                            ->rule('date_format:H:i')
                            ->visible(fn (Get $get): bool => (bool) $get('daily_report_enabled'))
                            ->required(fn (Get $get): bool => (bool) $get('daily_report_enabled')),
                        Toggle::make('email_reports_enabled')
                            ->label(__('budget.reports.email_enabled')),
                        Toggle::make('telegram_reports_enabled')
                            ->label(__('budget.reports.telegram_enabled')),
                        Toggle::make('notify_budget_alerts')
                            ->label(__('budget.reports.budget_alerts_enabled')),
                        Toggle::make('notify_monobank_failures')
                            ->label(__('budget.reports.monobank_failures_enabled')),
                        Toggle::make('notify_monobank_transactions')
                            ->label(__('budget.reports.monobank_transactions_enabled'))
                            ->helperText(__('budget.reports.monobank_transactions_help')),
                    ]),
            ]);
    }

    protected function getEmailFormComponent(): Component
    {
        return parent::getEmailFormComponent()
            ->helperText(function (): ?string {
                $user = $this->getUser();

                if ($user instanceof User && ! $user->hasDeliverableEmail()) {
                    return __('budget.profile.telegram_email_help');
                }

                return null;
            });
    }

    protected function getCurrentPasswordFormComponent(): Component
    {
        return parent::getCurrentPasswordFormComponent()
            ->visible(function (Get $get): bool {
                $user = $this->getUser();

                if (! $user instanceof User || ! $user->hasPassword()) {
                    return false;
                }

                return filled($get('password')) || ($get('email') !== $user->getAttributeValue('email'));
            })
            ->required(function (Get $get): bool {
                $user = $this->getUser();

                if (! $user instanceof User || ! $user->hasPassword()) {
                    return false;
                }

                return filled($get('password')) || ($get('email') !== $user->getAttributeValue('email'));
            });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (filled($data['password'] ?? null)) {
            $data['has_password'] = true;
        }

        return $data;
    }

    protected function beforeSave(): void
    {
        $user = $this->getUser();
        $this->previousLocale = $user instanceof User ? $user->locale : null;
        $this->localeChanged = false;
    }

    protected function afterSave(): void
    {
        $user = $this->getUser();

        if (! $user instanceof User) {
            return;
        }

        $locale = User::normalizeLocale($user->locale);

        if ($locale === null) {
            return;
        }

        $resolver = new LocaleResolver(app(LocaleSwitchPlugin::class));
        session()->put($resolver->sessionKey(), $locale);
        app()->setLocale($locale);

        $this->localeChanged = $this->previousLocale !== $locale;
    }

    protected function getRedirectUrl(): ?string
    {
        if ($this->localeChanged) {
            return static::getUrl();
        }

        return parent::getRedirectUrl();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('connectTelegram')
                ->label(__('budget.telegram.connect_action'))
                ->icon('heroicon-o-paper-airplane')
                ->color('info')
                ->visible(function (): bool {
                    $user = $this->getUser();

                    return $user instanceof User
                        && ! $user->hasTelegramLinked()
                        && filled(config('services.telegram.bot_username'));
                })
                ->url(function (): ?string {
                    $user = $this->getUser();

                    return $user instanceof User
                        ? app(TelegramAuthService::class)->createDeepLinkUrl($user)
                        : null;
                })
                ->openUrlInNewTab(),
            Action::make('unlinkTelegram')
                ->label(__('budget.telegram.unlink_action'))
                ->icon('heroicon-o-link-slash')
                ->color('danger')
                ->requiresConfirmation()
                ->visible(function (): bool {
                    $user = $this->getUser();

                    return $user instanceof User && $user->hasTelegramLinked();
                })
                ->action(function (): void {
                    $user = $this->getUser();

                    if (! $user instanceof User) {
                        return;
                    }

                    $user->forceFill([
                        'telegram_id' => null,
                        'telegram_username' => null,
                        'telegram_chat_id' => null,
                        'telegram_linked_at' => null,
                        'telegram_reports_enabled' => false,
                    ])->save();

                    Notification::make()
                        ->title(__('budget.telegram.unlinked_title'))
                        ->success()
                        ->send();
                }),
            Action::make('sendReportNow')
                ->label(__('budget.reports.send_now_action'))
                ->icon('heroicon-o-envelope')
                ->color('gray')
                ->action(function (NotificationDispatchService $dispatchService): void {
                    $user = $this->getUser();

                    if (! $user instanceof User) {
                        return;
                    }

                    $result = $dispatchService->sendReportToUser($user, force: true);

                    if (! $result['email'] && ! $result['telegram']) {
                        Notification::make()
                            ->title(__('budget.reports.send_nothing_title'))
                            ->body(__('budget.reports.send_nothing_body'))
                            ->warning()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('budget.reports.send_now_success'))
                        ->success()
                        ->send();
                }),
            Action::make('deleteAccount')
                ->label(__('budget.profile.delete_account_action'))
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading(__('budget.profile.delete_account_heading'))
                ->modalDescription(__('budget.profile.delete_account_description'))
                ->modalSubmitActionLabel(__('budget.profile.delete_account_confirm'))
                ->schema(function (): array {
                    $user = $this->getUser();

                    if ($user instanceof User && $user->hasPassword()) {
                        return [
                            TextInput::make('current_password')
                                ->label(__('budget.profile.delete_account_password'))
                                ->password()
                                ->revealable()
                                ->currentPassword(guard: Filament::getAuthGuard())
                                ->required(),
                        ];
                    }

                    return [
                        TextInput::make('confirmation')
                            ->label(__('budget.profile.delete_account_phrase_label'))
                            ->helperText(__('budget.profile.delete_account_phrase_help'))
                            ->placeholder('DELETE')
                            ->in(['DELETE'])
                            ->required(),
                    ];
                })
                ->action(function (DeleteUserAccountService $deleteUserAccountService): void {
                    $user = $this->getUser();

                    if (! $user instanceof User) {
                        return;
                    }

                    Filament::auth()->logout();
                    session()->invalidate();
                    session()->regenerateToken();

                    $deleteUserAccountService->delete($user);

                    Notification::make()
                        ->title(__('budget.profile.delete_account_success'))
                        ->success()
                        ->send();

                    $this->redirect(Filament::getLoginUrl() ?? '/login', navigate: false);
                }),
        ];
    }
}

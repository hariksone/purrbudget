<?php

namespace App\Filament\Pages\Auth;

use App\Models\McpOAuthClient;
use App\Models\McpToken;
use App\Models\User;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Family\FamilyAccessService;
use App\Services\Mcp\McpOAuthService;
use App\Services\Mcp\McpTokenService;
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
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Prunacatalin\FilamentLocaleSwitcher\LocaleResolver;
use Prunacatalin\FilamentLocaleSwitcher\LocaleSwitchPlugin;

class EditProfile extends BaseEditProfile
{
    public ?string $freshMcpToken = null;

    public ?string $freshMcpTokenName = null;

    public ?string $freshOAuthClientId = null;

    public ?string $freshOAuthClientSecret = null;

    public ?string $freshOAuthClientName = null;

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
                Section::make(__('budget.mcp.section_title'))
                    ->key('mcp_access')
                    ->description(__('budget.mcp.section_description'))
                    ->headerActions([
                        Action::make('createMcpToken')
                            ->label(__('budget.mcp.create_token_action'))
                            ->icon('heroicon-o-key')
                            ->color('primary')
                            ->schema([
                                TextInput::make('name')
                                    ->label(__('budget.mcp.token_name'))
                                    ->placeholder('Claude Desktop / Cursor / Antigravity')
                                    ->maxLength(120)
                                    ->required(),
                                Select::make('access_level')
                                    ->label(__('budget.mcp.access_level'))
                                    ->options([
                                        'read' => __('budget.mcp.levels.read'),
                                        'read_write' => __('budget.mcp.levels.read_write'),
                                    ])
                                    ->default('read')
                                    ->in(['read', 'read_write'])
                                    ->required(),
                            ])
                            ->action(function (array $data, McpTokenService $tokenService): void {
                                $user = $this->getUser();

                                if (! $user instanceof User) {
                                    return;
                                }

                                $abilities = ($data['access_level'] ?? 'read') === 'read_write'
                                    ? [McpToken::ABILITY_READ, McpToken::ABILITY_WRITE]
                                    : [McpToken::ABILITY_READ];

                                $created = $tokenService->createToken(
                                    user: $user,
                                    name: (string) ($data['name'] ?? 'MCP Client'),
                                    abilities: $abilities,
                                );

                                $this->freshMcpToken = $created['plain_text_token'];
                                $this->freshMcpTokenName = $created['token']->name;

                                Notification::make()
                                    ->title(__('budget.mcp.token_created_title'))
                                    ->success()
                                    ->send();
                            }),
                        Action::make('createOAuthClient')
                            ->label(__('budget.mcp.create_oauth_client_action'))
                            ->icon('heroicon-o-shield-check')
                            ->color('gray')
                            ->schema([
                                TextInput::make('name')
                                    ->label(__('budget.mcp.oauth_client_name'))
                                    ->placeholder('Google Gemini')
                                    ->maxLength(120)
                                    ->required(),
                                TextInput::make('redirect_uri')
                                    ->label(__('budget.mcp.oauth_redirect_uri'))
                                    ->helperText(__('budget.mcp.oauth_redirect_uri_help'))
                                    ->placeholder('https://...')
                                    ->url()
                                    ->maxLength(500)
                                    ->required(),
                            ])
                            ->action(function (array $data, McpOAuthService $oauthService): void {
                                $user = $this->getUser();

                                if (! $user instanceof User) {
                                    return;
                                }

                                try {
                                    $created = $oauthService->registerClient(
                                        name: (string) ($data['name'] ?? 'Google Gemini'),
                                        redirectUris: [(string) ($data['redirect_uri'] ?? '')],
                                        tokenEndpointAuthMethod: 'client_secret_post',
                                        owner: $user,
                                        isDynamic: false,
                                    );
                                } catch (\InvalidArgumentException $exception) {
                                    Notification::make()
                                        ->title($exception->getMessage())
                                        ->danger()
                                        ->send();

                                    return;
                                }

                                $this->freshOAuthClientId = $created['client']->client_id;
                                $this->freshOAuthClientSecret = $created['client_secret'];
                                $this->freshOAuthClientName = $created['client']->name;

                                Notification::make()
                                    ->title(__('budget.mcp.oauth_client_created_title'))
                                    ->success()
                                    ->send();
                            }),
                    ])
                    ->schema([
                        View::make('filament.pages.mcp-tokens-section')
                            ->viewData(fn (): array => $this->getMcpSectionViewData()),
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

    public function revokeMcpToken(int $tokenId): void
    {
        $user = $this->getUser();

        if (! $user instanceof User) {
            return;
        }

        $token = McpToken::query()
            ->where('user_id', $user->getKey())
            ->whereKey($tokenId)
            ->first();

        if (! $token instanceof McpToken) {
            return;
        }

        app(McpTokenService::class)->revoke($token);

        Notification::make()
            ->title(__('budget.mcp.token_revoked_title'))
            ->success()
            ->send();
    }

    public function dismissFreshMcpToken(): void
    {
        $this->freshMcpToken = null;
        $this->freshMcpTokenName = null;
    }

    public function dismissFreshOAuthClient(): void
    {
        $this->freshOAuthClientId = null;
        $this->freshOAuthClientSecret = null;
        $this->freshOAuthClientName = null;
    }

    public function deleteOAuthClient(int $clientId): void
    {
        $user = $this->getUser();

        if (! $user instanceof User) {
            return;
        }

        $client = McpOAuthClient::query()
            ->where('user_id', $user->getKey())
            ->whereKey($clientId)
            ->first();

        if (! $client instanceof McpOAuthClient) {
            return;
        }

        $client->delete();

        Notification::make()
            ->title(__('budget.mcp.oauth_client_deleted_title'))
            ->success()
            ->send();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getMcpSectionViewData(): array
    {
        $user = $this->getUser();
        $endpoint = url('/mcp/purrbudget');
        $timezone = $user instanceof User ? $user->preferredTimezone() : User::DEFAULT_TIMEZONE;

        $tokens = $user instanceof User
            ? $user->mcpTokens()
                ->latest('id')
                ->get()
                ->map(static fn (McpToken $token): array => [
                    'id' => (int) $token->getKey(),
                    'name' => (string) $token->name,
                    'can_write' => $token->canWrite(),
                    'last_used_at' => $token->last_used_at?->copy()->timezone($timezone)->format('d.m.Y H:i'),
                    'created_at' => $token->created_at?->copy()->timezone($timezone)->format('d.m.Y H:i') ?? '',
                ])
                ->all()
            : [];

        $oauthClients = $user instanceof User
            ? $user->mcpOAuthClients()
                ->where('is_dynamic', false)
                ->latest('id')
                ->get()
                ->map(static fn (McpOAuthClient $client): array => [
                    'id' => (int) $client->getKey(),
                    'name' => (string) $client->name,
                    'client_id' => (string) $client->client_id,
                    'redirect_uris' => is_array($client->redirect_uris) ? $client->redirect_uris : [],
                ])
                ->all()
            : [];

        $snippetToken = filled($this->freshMcpToken) ? (string) $this->freshMcpToken : 'YOUR_MCP_TOKEN';

        $configSnippet = (string) json_encode([
            'mcpServers' => [
                'purrbudget' => [
                    'url' => $endpoint,
                    'headers' => [
                        'Authorization' => "Bearer {$snippetToken}",
                    ],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'endpoint' => $endpoint,
            'freshToken' => $this->freshMcpToken,
            'freshTokenName' => $this->freshMcpTokenName,
            'freshOAuthClientId' => $this->freshOAuthClientId,
            'freshOAuthClientSecret' => $this->freshOAuthClientSecret,
            'freshOAuthClientName' => $this->freshOAuthClientName,
            'tokens' => $tokens,
            'oauthClients' => $oauthClients,
            'configSnippet' => $configSnippet,
        ];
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

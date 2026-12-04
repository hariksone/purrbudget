<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Models\Category;
use App\Models\User;
use App\Services\Telegram\TelegramAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('login page renders Telegram bot sign-in button only when bot username is configured', function () {
    config(['services.telegram.bot_username' => null]);

    $this->get('/login')
        ->assertSuccessful()
        ->assertDontSee(route('auth.telegram.start'));

    config(['services.telegram.bot_username' => 'purrbudget_bot']);

    $this->get('/login')
        ->assertSuccessful()
        ->assertDontSee('telegram-widget.js')
        ->assertSee(__('budget.telegram.login_via_bot'))
        ->assertSee('startLogin()');
});

test('guest can register and sign in via Telegram bot start command and polling', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
        'services.telegram.bot_username' => 'purrbudget_bot',
        'services.telegram.webhook_secret' => 'bot-secret',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $startResponse = $this->postJson(route('auth.telegram.start'))
        ->assertOk()
        ->assertJson(['status' => 'pending']);

    $botUrl = (string) $startResponse->json('url');
    expect($botUrl)->toStartWith('https://t.me/purrbudget_bot?start=login_');

    // Before confirmation in Telegram, status stays pending
    $this->getJson(route('auth.telegram.status'))
        ->assertOk()
        ->assertJson(['status' => 'pending']);

    $this->assertGuest();

    parse_str((string) parse_url($botUrl, PHP_URL_QUERY), $query);

    // User taps Start in Telegram bot -> new user must share phone first
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'bot-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 99887766],
                'from' => [
                    'id' => 99887766,
                    'first_name' => 'Олена',
                    'last_name' => 'Коваленко',
                    'username' => 'olena_k',
                ],
                'text' => '/start '.$query['start'],
            ],
        ])
        ->assertOk();

    // Still pending and user is NOT registered until phone is shared
    $this->getJson(route('auth.telegram.status'))
        ->assertOk()
        ->assertJson(['status' => 'pending']);

    expect(User::query()->where('telegram_id', '99887766')->exists())->toBeFalse();

    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '99887766'
        && ($request['reply_markup']['keyboard'][0][0]['request_contact'] ?? false) === true);

    // Forwarding someone else's contact must be rejected
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'bot-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 99887766],
                'from' => ['id' => 99887766],
                'contact' => [
                    'user_id' => 111111,
                    'phone_number' => '380991112233',
                    'first_name' => 'Other',
                ],
            ],
        ])
        ->assertOk();

    expect(User::query()->where('telegram_id', '99887766')->exists())->toBeFalse();

    // Sharing own contact registers user and approves login
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'bot-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 99887766],
                'from' => [
                    'id' => 99887766,
                    'first_name' => 'Олена',
                    'last_name' => 'Коваленко',
                    'username' => 'olena_k',
                ],
                'contact' => [
                    'user_id' => 99887766,
                    'phone_number' => '380991234567',
                    'first_name' => 'Олена',
                    'last_name' => 'Коваленко',
                ],
            ],
        ])
        ->assertOk();

    // Browser poll completes sign-in automatically
    $this->getJson(route('auth.telegram.status'))
        ->assertOk()
        ->assertJson([
            'status' => 'authenticated',
            'redirect' => url('/'),
        ]);

    $user = User::query()->where('telegram_id', '99887766')->firstOrFail();

    $this->assertAuthenticatedAs($user);

    expect($user->name)->toBe('Олена Коваленко')
        ->and($user->phone)->toBe('+380991234567')
        ->and($user->telegram_username)->toBe('olena_k')
        ->and($user->telegram_chat_id)->toBe('99887766')
        ->and($user->telegram_reports_enabled)->toBeTrue()
        ->and($user->hasDeliverableEmail())->toBeFalse()
        ->and(Category::query()->where('user_id', $user->id)->count())->toBeGreaterThan(25);

    Http::assertSent(fn (HttpRequest $request): bool => $request['chat_id'] === '99887766'
        && is_array($request['reply_markup']['keyboard'] ?? null)
        && ($request['reply_markup']['is_persistent'] ?? false) === true
        && str_contains((string) $request['text'], 'Олена Коваленко'));

    // Subsequent login for already-registered user succeeds immediately without asking phone again
    auth()->logout();
    session()->invalidate();

    $secondStart = $this->postJson(route('auth.telegram.start'))->assertOk();
    parse_str((string) parse_url((string) $secondStart->json('url'), PHP_URL_QUERY), $secondQuery);

    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'bot-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 99887766],
                'from' => [
                    'id' => 99887766,
                    'first_name' => 'Олена',
                    'username' => 'olena_updated',
                ],
                'text' => '/start '.$secondQuery['start'],
            ],
        ])
        ->assertOk();

    $this->getJson(route('auth.telegram.status'))
        ->assertOk()
        ->assertJson(['status' => 'authenticated']);

    $this->assertAuthenticatedAs($user);

    expect(User::query()->where('telegram_id', '99887766')->count())->toBe(1)
        ->and($user->fresh()->telegram_username)->toBe('olena_updated');
});

test('expired or mismatched session telegram login token is rejected', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
        'services.telegram.bot_username' => 'purrbudget_bot',
        'services.telegram.webhook_secret' => 'bot-secret',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    // Unknown token in webhook sends expired message
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'bot-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 555111],
                'from' => ['id' => 555111, 'first_name' => 'Stranger'],
                'text' => '/start login_nonexistenttoken123',
            ],
        ])
        ->assertOk();

    expect(User::query()->where('telegram_id', '555111')->exists())->toBeFalse();

    // Token approved for verifier A cannot be consumed with a different verifier
    $authService = app(TelegramAuthService::class);
    $challenge = $authService->createLoginChallenge();

    $authService->approveLoginToken($challenge['token'], [
        'id' => '555222',
        'first_name' => 'Owner',
    ]);

    $checkWithWrongVerifier = $authService->checkLoginChallenge($challenge['token'], 'wrong-verifier');

    expect($checkWithWrongVerifier['status'])->toBe('expired')
        ->and($checkWithWrongVerifier['user'])->toBeNull();
});

test('authenticated user can link via bot deep link and unlink telegram without hijacking another user', function () {
    config([
        'services.telegram.bot_token' => 'bot-token',
        'services.telegram.bot_username' => 'purrbudget_bot',
        'services.telegram.webhook_secret' => 'bot-secret',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    $existingOwner = User::factory()->create([
        'telegram_id' => '777777',
        'telegram_chat_id' => '777777',
    ]);
    $user = User::factory()->create();

    $authService = app(TelegramAuthService::class);
    $firstLinkUrl = $authService->createDeepLinkUrl($user);
    parse_str((string) parse_url((string) $firstLinkUrl, PHP_URL_QUERY), $firstQuery);

    // Attempt to bind already-taken Telegram ID fails
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'bot-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 777777],
                'from' => ['id' => 777777, 'username' => 'taken_user'],
                'text' => '/start '.$firstQuery['start'],
            ],
        ])
        ->assertOk();

    expect($user->fresh()->telegram_id)->toBeNull()
        ->and($existingOwner->fresh()->telegram_id)->toBe('777777');

    // Binding a free Telegram ID succeeds
    $secondLinkUrl = $authService->createDeepLinkUrl($user);
    parse_str((string) parse_url((string) $secondLinkUrl, PHP_URL_QUERY), $secondQuery);

    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'bot-secret')
        ->postJson(route('webhooks.telegram'), [
            'message' => [
                'chat' => ['id' => 888888],
                'from' => ['id' => 888888, 'username' => 'my_tg'],
                'text' => '/start '.$secondQuery['start'],
            ],
        ])
        ->assertOk();

    expect($user->fresh()->telegram_id)->toBe('888888')
        ->and($user->fresh()->telegram_username)->toBe('my_tg');

    $this->actingAs($user->fresh());

    Livewire::test(EditProfile::class)
        ->callAction('unlinkTelegram')
        ->assertNotified();

    expect($user->fresh()->telegram_id)->toBeNull()
        ->and($user->fresh()->telegram_chat_id)->toBeNull();
});

test('telegram-registered user can add email and set initial password without current password', function () {
    $telegramUser = app(TelegramAuthService::class)->authenticateOrRegister([
        'id' => '919191',
        'chat_id' => '919191',
        'username' => 'no_pass_user',
        'first_name' => 'Іван',
        'phone' => '+380991112233',
    ]);

    expect($telegramUser->hasPassword())->toBeFalse()
        ->and($telegramUser->hasDeliverableEmail())->toBeFalse();

    $this->actingAs($telegramUser);

    // Step 1: Add real email without being asked for a current password
    Livewire::test(EditProfile::class)
        ->fillForm([
            'name' => $telegramUser->name,
            'email' => 'ivan@example.com',
            'locale' => 'uk',
            'timezone' => 'Europe/Kyiv',
            'base_currency' => 'UAH',
            'report_frequency' => 'weekly',
            'report_send_time' => '09:00',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $telegramUser->refresh();

    expect($telegramUser->email)->toBe('ivan@example.com')
        ->and($telegramUser->hasDeliverableEmail())->toBeTrue()
        ->and($telegramUser->hasPassword())->toBeFalse();

    // Step 2: Set an initial password later, still without needing a current password
    Livewire::test(EditProfile::class)
        ->fillForm([
            'name' => $telegramUser->name,
            'email' => 'ivan@example.com',
            'locale' => 'uk',
            'timezone' => 'Europe/Kyiv',
            'base_currency' => 'UAH',
            'report_frequency' => 'weekly',
            'report_send_time' => '09:00',
            'password' => 'MyNewPassword123!',
            'passwordConfirmation' => 'MyNewPassword123!',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $telegramUser->refresh();

    expect($telegramUser->hasPassword())->toBeTrue();

    // Step 3: Once a password is set, changing email now requires currentPassword
    Livewire::test(EditProfile::class)
        ->fillForm([
            'name' => $telegramUser->name,
            'email' => 'ivan.second@example.com',
            'locale' => 'uk',
            'timezone' => 'Europe/Kyiv',
            'base_currency' => 'UAH',
            'report_frequency' => 'weekly',
            'report_send_time' => '09:00',
        ])
        ->call('save')
        ->assertHasFormErrors(['currentPassword']);

    expect($telegramUser->fresh()->email)->toBe('ivan@example.com');
});

<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function signTelegramPayload(array $payload, string $botToken): array
{
    ksort($payload);

    $dataCheckString = collect($payload)
        ->map(fn (mixed $value, string $key): string => "{$key}={$value}")
        ->implode("\n");

    $secretKey = hash('sha256', $botToken, true);
    $payload['hash'] = hash_hmac('sha256', $dataCheckString, $secretKey);

    return $payload;
}

test('login page renders Telegram login widget only when bot username is configured', function () {
    config(['services.telegram.bot_username' => null]);

    $this->get('/login')
        ->assertSuccessful()
        ->assertDontSee('telegram-widget.js');

    config(['services.telegram.bot_username' => 'purrbudget_bot']);

    $this->get('/login')
        ->assertSuccessful()
        ->assertSee('telegram-widget.js')
        ->assertSee('data-telegram-login="purrbudget_bot"', false);
});

test('valid telegram callback registers new user on first login and authenticates existing user afterwards', function () {
    $botToken = '123456:test-telegram-bot-token';
    config(['services.telegram.bot_token' => $botToken]);

    $payload = signTelegramPayload([
        'id' => '99887766',
        'first_name' => 'Олена',
        'last_name' => 'Коваленко',
        'username' => 'olena_k',
        'auth_date' => now()->timestamp,
    ], $botToken);

    $this->get(route('auth.telegram.callback', $payload))
        ->assertRedirect('/');

    $user = User::query()->where('telegram_id', '99887766')->firstOrFail();

    $this->assertAuthenticatedAs($user);

    expect($user->name)->toBe('Олена Коваленко')
        ->and($user->telegram_username)->toBe('olena_k')
        ->and($user->telegram_chat_id)->toBe('99887766')
        ->and($user->telegram_reports_enabled)->toBeTrue()
        ->and($user->hasDeliverableEmail())->toBeFalse()
        ->and(Category::query()->where('user_id', $user->id)->count())->toBeGreaterThan(25);

    auth()->logout();

    $secondPayload = signTelegramPayload([
        'id' => '99887766',
        'first_name' => 'Олена',
        'username' => 'olena_updated',
        'auth_date' => now()->timestamp,
    ], $botToken);

    $this->get(route('auth.telegram.callback', $secondPayload))
        ->assertRedirect('/');

    $this->assertAuthenticatedAs($user);

    expect(User::query()->where('telegram_id', '99887766')->count())->toBe(1)
        ->and($user->fresh()->telegram_username)->toBe('olena_updated');
});

test('invalid or expired telegram callback payload is rejected', function () {
    $botToken = '123456:test-telegram-bot-token';
    config(['services.telegram.bot_token' => $botToken]);

    $tamperedPayload = signTelegramPayload([
        'id' => '555111',
        'first_name' => 'Hacker',
        'auth_date' => now()->timestamp,
    ], $botToken);
    $tamperedPayload['id'] = '555222';

    $this->get(route('auth.telegram.callback', $tamperedPayload))
        ->assertRedirect('/login');

    $this->assertGuest();

    $expiredPayload = signTelegramPayload([
        'id' => '555111',
        'first_name' => 'Stale',
        'auth_date' => now()->subDays(2)->timestamp,
    ], $botToken);

    $this->get(route('auth.telegram.callback', $expiredPayload))
        ->assertRedirect('/login');

    $this->assertGuest();
});

test('authenticated user can link and unlink telegram while preventing hijacking another users telegram id', function () {
    $botToken = '123456:test-telegram-bot-token';
    config(['services.telegram.bot_token' => $botToken]);

    $existingOwner = User::factory()->create([
        'telegram_id' => '777777',
        'telegram_chat_id' => '777777',
    ]);
    $user = User::factory()->create();

    $takenPayload = signTelegramPayload([
        'id' => '777777',
        'first_name' => 'Taken',
        'auth_date' => now()->timestamp,
    ], $botToken);

    $this->actingAs($user)
        ->get(route('auth.telegram.callback', $takenPayload))
        ->assertRedirect('/profile');

    expect($user->fresh()->telegram_id)->toBeNull()
        ->and($existingOwner->fresh()->telegram_id)->toBe('777777');

    $ownPayload = signTelegramPayload([
        'id' => '888888',
        'first_name' => 'My Account',
        'username' => 'my_tg',
        'auth_date' => now()->timestamp,
    ], $botToken);

    $this->actingAs($user)
        ->get(route('auth.telegram.callback', $ownPayload))
        ->assertRedirect('/profile');

    expect($user->fresh()->telegram_id)->toBe('888888')
        ->and($user->fresh()->telegram_username)->toBe('my_tg');

    Livewire::test(EditProfile::class)
        ->callAction('unlinkTelegram')
        ->assertNotified();

    expect($user->fresh()->telegram_id)->toBeNull()
        ->and($user->fresh()->telegram_chat_id)->toBeNull();
});

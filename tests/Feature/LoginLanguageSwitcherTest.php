<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Prunacatalin\FilamentLocaleSwitcher\LocaleSwitchPlugin;

uses(RefreshDatabase::class);

test('guests can switch languages from the login page', function () {
    $expectedStylesheetVersion = (string) filemtime(public_path('css/app/custom-stylesheet.css'));

    $this->get('/login')
        ->assertSuccessful()
        ->assertSee('Українська')
        ->assertSee('English')
        ->assertSee('mur-locale-flag', false)
        ->assertSee("custom-stylesheet.css?v={$expectedStylesheetVersion}", false);

    $this->from('/login')
        ->post(route('filament-locale-switcher.switch', ['locale' => 'en']))
        ->assertRedirect('/login')
        ->assertSessionHas('filament_locale_switcher.locale', 'en');
});

test('topbar locale switcher renders crisp SVG flags instead of raw emojis', function () {
    $html = view('filament-locale-switcher::dropdown', [
        'plugin' => app(LocaleSwitchPlugin::class),
        'current' => 'en',
    ])->render();

    expect($html)
        ->toContain('mur-locale-trigger')
        ->toContain('mur-locale-flag')
        ->toContain('EN')
        ->toContain('Українська')
        ->toContain('English')
        ->not->toContain('🇬🇧')
        ->not->toContain('🇺🇦');
});

test('authenticated user locale can be updated from profile settings and topbar switcher', function () {
    $user = User::factory()->create([
        'locale' => 'en',
        'base_currency' => 'UAH',
    ]);

    $this->actingAs($user);

    Livewire::test(EditProfile::class)
        ->fillForm([
            'name' => $user->name,
            'email' => $user->email,
            'locale' => 'uk',
            'timezone' => 'Europe/Warsaw',
            'base_currency' => 'UAH',
            'report_frequency' => 'weekly',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->fresh()->locale)->toBe('uk')
        ->and($user->fresh()->timezone)->toBe('Europe/Warsaw')
        ->and(session('filament_locale_switcher.locale'))->toBe('uk')
        ->and(app()->getLocale())->toBe('uk');

    $this->from('/')
        ->post(route('filament-locale-switcher.switch', ['locale' => 'en']))
        ->assertRedirect('/')
        ->assertSessionHas('filament_locale_switcher.locale', 'en');

    expect($user->fresh()->locale)->toBe('en');
});

test('transactions timeline and CSV export display times in user profile timezone defaulting to Kyiv', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'name' => 'Mono',
        'currency' => 'UAH',
    ]);

    Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'created_by' => $user->id,
        'type' => 'expense',
        'amount' => 100,
        'note' => 'Київський час тест',
        'happened_at' => '2026-12-04 10:24:00',
    ]);

    expect($user->preferredTimezone())->toBe('Europe/Kyiv');

    // Default Kyiv timezone (UTC+2 in December): 10:24 UTC -> 12:24
    $this->actingAs($user)
        ->get('/transactions')
        ->assertSuccessful()
        ->assertSee('Київський час тест')
        ->assertSee('12:24');

    $kyivCsv = $this->actingAs($user)
        ->get(route('exports.transactions.csv'))
        ->streamedContent();

    expect($kyivCsv)->toContain('2026-12-04;12:24');

    // Switching profile timezone to Warsaw (UTC+1 in December): 10:24 UTC -> 11:24
    $user->update(['timezone' => 'Europe/Warsaw']);

    $this->actingAs($user->fresh())
        ->get('/transactions')
        ->assertSuccessful()
        ->assertSee('11:24');

    $warsawCsv = $this->actingAs($user->fresh())
        ->get(route('exports.transactions.csv'))
        ->streamedContent();

    expect($warsawCsv)->toContain('2026-12-04;11:24');
});

<?php

use App\Filament\Pages\Auth\EditProfile;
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
            'base_currency' => 'UAH',
            'report_frequency' => 'weekly',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->fresh()->locale)->toBe('uk')
        ->and(session('filament_locale_switcher.locale'))->toBe('uk')
        ->and(app()->getLocale())->toBe('uk');

    $this->from('/')
        ->post(route('filament-locale-switcher.switch', ['locale' => 'en']))
        ->assertRedirect('/')
        ->assertSessionHas('filament_locale_switcher.locale', 'en');

    expect($user->fresh()->locale)->toBe('en');
});

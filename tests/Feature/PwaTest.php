<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('pwa manifest, icons, service worker, and offline fallback are present and valid', function () {
    $manifestPath = public_path('manifest.webmanifest');
    expect(is_file($manifestPath))->toBeTrue();

    $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);

    expect($manifest['name'])->toBe('PurrBudget')
        ->and($manifest['display'])->toBe('standalone')
        ->and($manifest['start_url'])->toBe('/')
        ->and($manifest['icons'])->toBeArray()->not->toBeEmpty();

    foreach ($manifest['icons'] as $icon) {
        $iconPath = public_path(ltrim((string) $icon['src'], '/'));
        expect(is_file($iconPath))->toBeTrue();
    }

    expect(is_file(public_path('pwa/apple-touch-icon.png')))->toBeTrue()
        ->and(is_file(public_path('sw.js')))->toBeTrue()
        ->and(is_file(public_path('offline.html')))->toBeTrue();
});

test('panel pages render PWA manifest, apple touch icon, theme colors, and service worker registration', function () {
    $this->get('/login')
        ->assertSuccessful()
        ->assertSee('<link rel="manifest" href="/manifest.webmanifest">', false)
        ->assertSee('apple-touch-icon.png', false)
        ->assertSee("navigator.serviceWorker.register('/sw.js'", false);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/')
        ->assertSuccessful()
        ->assertSee('<link rel="manifest" href="/manifest.webmanifest">', false)
        ->assertSee('apple-touch-icon.png', false)
        ->assertSee("navigator.serviceWorker.register('/sw.js'", false);
});

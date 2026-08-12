<?php

test('guests can switch languages from the login page', function () {
    $this->get('/login')
        ->assertSuccessful()
        ->assertSee('Українська')
        ->assertSee('English');

    $this->from('/login')
        ->post(route('filament-locale-switcher.switch', ['locale' => 'en']))
        ->assertRedirect('/login')
        ->assertSessionHas('filament_locale_switcher.locale', 'en');
});

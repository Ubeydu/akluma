<?php

use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * The welcome page's only content-level call to action was "Try without registering", and on
 * a phone the header showed nothing but the logo and the hamburger, so a visitor had no visible
 * way to sign up. Guests now get a register button beside the hero action, a Register pill in
 * the mobile header bar and a closing band with both actions. Signed-in users see none of it.
 */
it('offers a guest the register action in the hero, the mobile header and the closing band', function (string $locale, string $registerPath) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee(__('hero_cta_register', [], $locale))
        ->assertSee(__('closing_cta_heading', [], $locale))
        ->assertSeeInOrder([
            "/{$locale}/{$registerPath}\"",
            "/{$locale}/{$registerPath}\"",
            "/{$locale}/{$registerPath}\"",
        ], false);
})->with([
    ['en', 'register'],
    ['fr', 'inscription'],
    ['tr', 'kayit-ol'],
]);

it('hides the register actions from a signed-in user on the welcome page', function () {
    $user = User::factory()->create(['language' => 'en']);

    actingAs($user)
        ->get('/en')
        ->assertOk()
        ->assertDontSee(__('hero_cta_register', [], 'en'))
        ->assertSee(__('closing_cta_heading', [], 'en'));
});

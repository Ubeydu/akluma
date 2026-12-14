<?php

/**
 * Every guest page outside the welcome page renders the shared guest header. Its Register
 * link was gated on Route::has('localized.register'), a name that does not exist because
 * routes are registered per locale (localized.register.en, .fr, .tr), so the link never
 * rendered on any of those pages. The guard must ask for the current locale's name.
 */
it('shows the register link in the guest header on the create-piggy-bank chooser', function (string $locale, string $chooserPath, string $registerPath) {
    $this->get("/{$locale}/{$chooserPath}")
        ->assertOk()
        ->assertSee("/{$locale}/{$registerPath}\"", false);
})->with([
    ['en', 'create-piggy-bank/choose-type', 'register'],
    ['fr', 'creer-tirelire/choisir-type', 'inscription'],
    ['tr', 'kumbara-olustur/tur-sec', 'kayit-ol'],
]);

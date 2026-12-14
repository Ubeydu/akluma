<?php

use App\Models\User;

beforeEach(function () {
    config([
        'services.plausible.enabled' => true,
        'services.plausible.script_id' => 'pa-test123',
    ]);
});

// ──────────────────────────────────────────────────
// Guests
// ──────────────────────────────────────────────────

it('loads the script for a guest on every page shell', function (string $url) {
    $this->get($url)
        ->assertOk()
        ->assertSee('<script async src="/stats/js"></script>', false)
        ->assertSee('plausible.init({ endpoint: "\/stats\/event" })', false);
})->with([
    'welcome (standalone)' => '/en',
    'privacy (app layout)' => fn () => localizedRoute('localized.privacy', [], 'en'),
    'about (app layout)' => fn () => localizedRoute('localized.about', [], 'en'),
    'login (guest layout)' => fn () => localizedRoute('localized.login', [], 'en'),
    'guest creation flow (app layout)' => fn () => localizedRoute('localized.create-piggy-bank.choose-type', [], 'en'),
]);

it('loads the script only once per page', function () {
    $html = $this->get('/en/privacy-policy')->getContent();

    expect(substr_count($html, 'src="/stats/js"'))->toBe(1);
});

// ──────────────────────────────────────────────────
// Off
// ──────────────────────────────────────────────────

it('loads nothing when disabled', function () {
    config(['services.plausible.enabled' => false]);

    $this->get('/en')->assertOk()->assertDontSee('/stats/js', false);
    $this->get('/en/privacy-policy')->assertOk()->assertDontSee('/stats/js', false);
});

it('loads nothing for a logged-in user', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/en/dashboard')->assertOk()->assertDontSee('/stats/js', false);
    $this->actingAs($user)->get('/en/privacy-policy')->assertOk()->assertDontSee('/stats/js', false);
});

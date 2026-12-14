<?php

use App\Models\User;

beforeEach(function () {
    config([
        'services.plausible.enabled' => true,
        'services.plausible.script_id' => 'pa-test123',
    ]);
});

it('serves the page that sets the ignore flag', function () {
    $this->get('/stats/ignore-me')
        ->assertOk()
        ->assertSee("localStorage.setItem('plausible_ignore', 'true')", false)
        ->assertSee('id="plausible-ignore-toggle"', false);
});

it('keeps the page out of search engines', function () {
    $this->get('/stats/ignore-me')
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
});

it('does not load the plausible script on the page', function () {
    $this->get('/stats/ignore-me')
        ->assertOk()
        ->assertDontSee('/stats/js', false)
        ->assertDontSee('plausible.init', false);
});

it('serves the page while plausible is disabled', function () {
    config(['services.plausible.enabled' => false]);

    $this->get('/stats/ignore-me')
        ->assertOk()
        ->assertSee("localStorage.setItem('plausible_ignore', 'true')", false);
});

it('serves the page to a logged-in user', function () {
    $this->actingAs(User::factory()->create())
        ->get('/stats/ignore-me')
        ->assertOk()
        ->assertDontSee('/stats/js', false);
});

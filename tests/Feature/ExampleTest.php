<?php

use App\Models\User;
use Illuminate\Routing\UrlGenerator;

/**
 * Sets the root asset() builds from, the way the UrlGenerator constructor stores
 * ASSET_URL. useAssetOrigin('/') cannot do it: it trims the slash to an empty
 * string, which asset() treats as unset.
 */
function useAssetRoot(?string $root): void
{
    $generator = app(UrlGenerator::class);

    (new ReflectionProperty($generator, 'assetRoot'))->setValue($generator, $root);
}

it('redirects the base URL to the localized welcome page', function () {
    $response = $this->get('/');

    $response->assertRedirect('/en');
});

it('returns a successful response for the localized welcome page', function () {
    $response = $this->get('/en');

    $response->assertStatus(200);
});

it('renders welcome hreflang alternates with a slash between host and locale', function (string $page) {
    $response = $this->get($page)->assertOk();

    foreach (['en', 'tr', 'fr'] as $locale) {
        $response->assertSee('<link rel="alternate" hreflang="'.$locale.'" href="'.url('/'.$locale).'" />', false);
    }

    $response->assertSee('<link rel="alternate" hreflang="x-default" href="'.url('/en').'" />', false);
})->with(['/en', '/tr', '/fr']);

it('renders a large link preview image on the welcome page and both public layouts', function (string $page, ?string $assetUrl) {
    useAssetRoot($assetUrl);

    $image = url('images/og-image.png');

    expect($image)->toStartWith('http');

    $this->get($page)
        ->assertOk()
        ->assertSee('<meta property="og:image" content="'.$image.'">', false)
        ->assertSee('<meta name="twitter:card" content="summary_large_image">', false)
        ->assertSee('<meta name="twitter:image" content="'.$image.'">', false);
})->with(['/en', '/fr', '/en/login', '/en/about'])
    ->with(['ASSET_URL empty' => null, 'ASSET_URL a bare slash, as on production' => '/']);

it('gives the welcome page structured data an absolute logo URL', function (string $page, ?string $assetUrl) {
    useAssetRoot($assetUrl);

    $this->get($page)
        ->assertOk()
        ->assertSee('"logo":'.json_encode(url('apple-touch-icon.png')), false);
})->with(['/en', '/tr', '/fr'])
    ->with(['ASSET_URL empty' => null, 'ASSET_URL a bare slash, as on production' => '/']);

it('lists the Google Play listing in the welcome page structured data', function (string $page) {
    $this->get($page)
        ->assertOk()
        ->assertSee('"sameAs":["https:\/\/play.google.com\/store\/apps\/details?id=com.akluma.app"]', false);
})->with(['/en', '/tr', '/fr']);

it('ships the link preview image at the size the meta tags declare', function () {
    expect(getimagesize(public_path('images/og-image.png'))[0])->toBe(1200)
        ->and(getimagesize(public_path('images/og-image.png'))[1])->toBe(630);
});

// ──────────────────────────────────────────────────
// Signed-in visitors land on their piggy banks (#502)
//
// Every case below creates its own user, because SetLocaleFromUrl rewrites
// users.language on any locale-prefixed request, and UserFactory randomises
// the column, so the expected target has to be pinned per test.
// ──────────────────────────────────────────────────

it('redirects a signed-in English user from the base URL to their piggy banks', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    $this->actingAs($user)
        ->get('/')
        ->assertRedirect('/en/piggy-banks');
});

it('redirects a signed-in Turkish user from the base URL to their piggy banks', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'tr']);

    $this->actingAs($user)
        ->get('/')
        ->assertRedirect('/tr/kumbaralarim');
});

it('redirects a signed-in French user from the base URL to their piggy banks', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'fr']);

    $this->actingAs($user)
        ->get('/')
        ->assertRedirect('/fr/mes-tirelires');
});

it('still serves the welcome page to a signed-in user visiting a locale URL', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    $this->actingAs($user)
        ->get('/en')
        ->assertOk()
        ->assertViewIs('welcome');
});

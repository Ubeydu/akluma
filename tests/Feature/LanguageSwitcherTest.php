<?php

use App\Helpers\RouteHelper;
use App\Models\PiggyBank;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Resolve $path as if it were the current request, then ask for the same page in $locale.
 */
function currentRouteInLocaleFrom(string $path, string $locale): string
{
    $request = Request::create($path);
    $route = app('router')->getRoutes()->match($request);
    $request->setRouteResolver(fn () => $route);
    app()->instance('request', $request);

    return RouteHelper::currentRouteInLocale($locale);
}

it('maps a page to the same page in another locale with its translated slug', function (string $locale, string $expected) {
    expect(currentRouteInLocaleFrom('/en/about', $locale))->toBe(url($expected));
})->with([
    'french' => ['fr', '/fr/a-propos'],
    'turkish' => ['tr', '/tr/hakkinda'],
    'same locale' => ['en', '/en/about'],
]);

it('keeps route parameters and the query string', function () {
    expect(currentRouteInLocaleFrom('/en/piggy-banks/12?page=2', 'fr'))
        ->toBe(url('/fr/mes-tirelires/12?page=2'));
});

it('maps the welcome page, which has no per-locale route names', function () {
    expect(currentRouteInLocaleFrom('/en', 'fr'))->toBe(url('/fr'));
});

it('sends a guest on a page with no localized counterpart to the welcome page', function () {
    expect(currentRouteInLocaleFrom('/sitemap.xml', 'fr'))->toBe(url('/fr'));
});

it('sends a signed-in user on a page with no localized counterpart to the piggy banks list', function () {
    $this->actingAs(User::factory()->create());

    expect(currentRouteInLocaleFrom('/sitemap.xml', 'fr'))->toBe(url('/fr/mes-tirelires'));
});

it('falls back when the request has no route at all', function () {
    app()->instance('request', Request::create('/no-such-page'));

    expect(RouteHelper::currentRouteInLocale('tr'))->toBe(url('/tr'));
});

it('links a guest on the type choice page to the same page in each locale', function () {
    $this->get('/en/create-piggy-bank/choose-type')
        ->assertOk()
        ->assertSee('href="'.url('/fr/creer-tirelire/choisir-type').'"', false)
        ->assertSee('href="'.url('/tr/kumbara-olustur/tur-sec').'"', false)
        ->assertDontSee('/language/fr');
});

it('switches a signed-in user to the same piggy bank page in the new locale and saves the language', function () {
    $user = User::factory()->create(['language' => 'en']);
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create();
    $frenchUrl = url("/fr/mes-tirelires/{$piggyBank->id}");

    $this->actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('href="'.$frenchUrl.'"', false);

    $this->actingAs($user)->get($frenchUrl)->assertOk();

    expect($user->fresh()->language)->toBe('fr');
});

it('no longer serves the old language switch route', function () {
    $this->get('/language/fr')->assertRedirect('/en');
});

it('gives a guest on the public pages a language menu that keeps the page', function (string $path, string $frenchPath) {
    $this->get($path)
        ->assertOk()
        ->assertSee('href="'.url($frenchPath).'"', false);
})->with([
    'about' => ['/en/about', '/fr/a-propos'],
    'terms' => ['/en/terms-of-service', '/fr/conditions-utilisation'],
    'privacy' => ['/en/privacy-policy', '/fr/politique-confidentialite'],
    'refund' => ['/en/refund-policy', '/fr/politique-remboursement'],
    'pricing' => ['/en/pricing', '/fr/tarifs'],
]);

<?php

use App\Models\User;

/**
 * The public Pricing page Paddle's domain review asks for (#978): the free plan, Premium's
 * prices from config/features.php and its features from the catalogue, and nothing to buy.
 */
it('loads the pricing page in each language', function (string $path, string $heading) {
    $this->get($path)
        ->assertOk()
        ->assertSee($heading);
})->with([
    'en' => ['/en/pricing', 'Pricing'],
    'tr' => ['/tr/fiyatlar', 'Fiyatlar'],
    'fr' => ['/fr/tarifs', 'Tarifs'],
]);

it('shows the dollar prices only, and the yearly saving', function () {
    $this->get('/en/pricing')
        ->assertOk()
        ->assertSee('$2.99 a month')
        ->assertSee('or $19.99 a year')
        ->assertSee('Other currencies are converted at checkout.')
        ->assertSee('Save 44%')
        ->assertDontSee('€');
});

it('lists every premium feature from the catalogue', function () {
    $this->get('/en/pricing')
        ->assertOk()
        ->assertSee('Statistics: the money you put in and took out')
        ->assertSee('What your plans ask for this month')
        ->assertSee('Inviting people into a shared piggy bank');
});

it('drops a feature from the premium list when it moves to free', function () {
    config()->set('features.tiers.statistics', 'free');

    $this->get('/en/pricing')
        ->assertOk()
        ->assertDontSee('Statistics: the money you put in and took out')
        ->assertSee('Inviting people into a shared piggy bank');
});

it('says premium is not on sale and links the refund policy', function () {
    $this->get('/en/pricing')
        ->assertOk()
        ->assertSee('Premium is not on sale yet.')
        ->assertSee('href="'.url('/en/refund-policy').'"', false);
});

it('offers nothing to buy', function () {
    $content = $this->get('/en/pricing')->assertOk()->getContent();

    expect($content)->not->toContain('paddle.com/checkout')
        ->and($content)->not->toContain('Subscribe')
        ->and($content)->not->toContain('Buy ');
});

it('links paddle and says card details never reach akluma', function () {
    $this->get('/en/pricing')
        ->assertOk()
        ->assertSee('href="https://www.paddle.com"', false)
        ->assertSee('your card details go to Paddle and never reach Akluma')
        ->assertSee('certified under PCI DSS')
        ->assertSee('(SOC 2 Type II)');
});

it('loads the pricing page for a signed-in user', function () {
    $this->actingAs(User::factory()->create())
        ->get('/en/pricing')
        ->assertOk()
        ->assertSee('$2.99 a month');
});

it('links pricing from the footer in a block shown only in a browser', function () {
    $content = $this->get('/en/about')->assertOk()->getContent();

    expect($content)->toMatch('#<span data-purchase[^>]*>\s*<span[^>]*>&bull;</span>\s*<a href="'.preg_quote(url('/en/pricing'), '#').'"#');
});

/**
 * Inside the Play app the page keeps only the plans' names and feature lists (#986). The
 * hiding itself runs in the browser, so this checks which elements carry data-purchase.
 */
it('marks prices and billing text as purchase elements', function (string $text) {
    $content = $this->get('/en/pricing')->assertOk()->getContent();

    expect($content)->toMatch('#<p data-purchase [^>]*>[^<]*'.preg_quote($text, '#').'#');
})->with([
    'monthly price' => ['$2.99 a month'],
    'yearly price' => ['or $19.99 a year'],
    'other currencies' => ['Other currencies are converted at checkout.'],
    'status' => ['Premium is not on sale yet.'],
    'billing' => ['Payments are handled by'],
]);

it('leaves the plans and their features visible inside the app', function () {
    $content = $this->get('/en/pricing')->assertOk()->getContent();

    expect(substr_count($content, '<p data-purchase '))->toBe(5)
        ->and($content)->not->toMatch('#<(?:h1|h2|ul|li)[^>]*data-purchase#')
        ->and($content)->toMatch('#<p class="mt-6 font-medium">Everything in the free plan, plus:#');
});

it('lists the pricing page in the sitemap', function () {
    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertSee(url('/en/pricing'), false)
        ->assertSee(url('/tr/fiyatlar'), false)
        ->assertSee(url('/fr/tarifs'), false);
});

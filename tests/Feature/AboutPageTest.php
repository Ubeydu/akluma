<?php

use App\Models\User;

// ──────────────────────────────────────────────────
// Page Loads
// ──────────────────────────────────────────────────

it('loads the about page in English', function () {
    app()->setLocale('en');

    $this->get('/en/about')
        ->assertOk()
        ->assertSee('About Akluma');
});

it('loads the about page in Turkish', function () {
    app()->setLocale('tr');

    $this->get('/tr/hakkinda')
        ->assertOk()
        ->assertSee('Akluma Hakkında');
});

it('loads the about page in French', function () {
    app()->setLocale('fr');

    $this->get('/fr/a-propos')
        ->assertOk()
        ->assertSee('À propos d\'Akluma');
});

// ──────────────────────────────────────────────────
// Meta Tags
// ──────────────────────────────────────────────────

it('renders English meta tags', function () {
    app()->setLocale('en');

    $this->get('/en/about')
        ->assertOk()
        ->assertSee('About Akluma - Free Savings Tracker', false)
        ->assertSee('free savings tracker', false);
});

it('renders Turkish meta tags', function () {
    app()->setLocale('tr');

    $this->get('/tr/hakkinda')
        ->assertOk()
        ->assertSee('Ücretsiz Akıllı Kumbara', false)
        ->assertSee('para biriktirmenin kolay yolu', false);
});

it('renders French meta tags', function () {
    app()->setLocale('fr');

    $this->get('/fr/a-propos')
        ->assertOk()
        ->assertSee('Suivi d\'épargne en ligne gratuit')
        ->assertSee('suivi d\'épargne en ligne gratuit');
});

// ──────────────────────────────────────────────────
// Content Sections
// ──────────────────────────────────────────────────

it('renders all content sections in English', function () {
    app()->setLocale('en');

    $this->get('/en/about')
        ->assertOk()
        ->assertSee('What is Akluma?')
        ->assertSee('Why I Built It')
        ->assertSee('How It Works')
        ->assertSee('Who Is Behind Akluma?')
        ->assertSee('Get in Touch');
});

it('renders the create piggy bank CTA link', function () {
    app()->setLocale('en');

    $this->get('/en/about')
        ->assertOk()
        ->assertSee('Create a Piggy Bank')
        ->assertSee('/en/create-piggy-bank/choose-type', false);
});

// ──────────────────────────────────────────────────
// Android app (#1058)
// ──────────────────────────────────────────────────

it('names the Android app with a plain Google Play link that the installed app hides', function (string $path, string $text, string $link) {
    $content = $this->get($path)
        ->assertOk()
        ->assertSee($text)
        ->assertSee($link)
        ->getContent();

    preg_match('#<p[^>]*data-hide-in-twa[^>]*>.*?</p>#s', $content, $paragraph);

    expect($paragraph)->not->toBeEmpty()
        ->and($paragraph[0])->toContain('href="https://play.google.com/store/apps/details?id=com.akluma.app"')
        ->and($paragraph[0])->not->toContain('referrer=');
})->with([
    'en' => ['/en/about', 'There is also an Android app:', 'Akluma on Google Play'],
    'fr' => ['/fr/a-propos', 'Il existe aussi une application Android :', 'Akluma sur Google Play'],
    'tr' => ['/tr/hakkinda', 'Android uygulaması da var:', "Google Play'de Akluma"],
]);

// ──────────────────────────────────────────────────
// Sitemap
// ──────────────────────────────────────────────────

it('includes the about page in the sitemap for all locales', function () {
    $response = $this->get('/sitemap.xml');

    $response->assertOk()
        ->assertSee('/en/about', false)
        ->assertSee('/tr/hakkinda', false)
        ->assertSee('/fr/a-propos', false);
});

// ──────────────────────────────────────────────────
// Footer
// ──────────────────────────────────────────────────

it('shows the footer with about link on the terms page', function () {
    app()->setLocale('en');

    $this->get('/en/terms-of-service')
        ->assertOk()
        ->assertSee('About Akluma')
        ->assertSee('/en/about', false);
});

it('shows the footer with about link for authenticated users', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/en/about')
        ->assertOk()
        ->assertSee('About Akluma');
});

// ──────────────────────────────────────────────────
// Paid plan copy (#978)
// ──────────────────────────────────────────────────

it('says Akluma never holds money and no longer claims to be 100% free', function (string $path, string $statement, string $oldLine) {
    $this->get($path)
        ->assertOk()
        ->assertSee($statement)
        ->assertDontSee($oldLine);
})->with([
    'en' => ['/en/about', 'Akluma never holds, moves or invests your money', 'Akluma is currently 100% free.'],
    'tr' => ['/tr/hakkinda', 'Akluma paranı asla tutmaz', 'Akluma şu an %100 ücretsiz.'],
    'fr' => ['/fr/a-propos', 'Akluma ne détient, ne déplace et n\'investit jamais votre argent', 'Akluma est actuellement 100% gratuit.'],
]);

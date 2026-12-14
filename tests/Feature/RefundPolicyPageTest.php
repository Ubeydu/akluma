<?php

use App\Models\User;

/**
 * The Refund Policy page Paddle's domain review asks for (#978): one URL per locale,
 * linked from the footer next to Terms and Privacy.
 */
it('loads the refund policy in each language with the 30-day promise', function (string $path, string $heading, string $promise) {
    $this->get($path)
        ->assertOk()
        ->assertSee($heading)
        ->assertSee($promise);
})->with([
    'en' => ['/en/refund-policy', 'Refund Policy', 'within 30 days of any payment'],
    'tr' => ['/tr/iade-politikasi', 'İade Politikası', '30 gün içinde'],
    'fr' => ['/fr/politique-remboursement', 'Politique de remboursement', 'dans les 30 jours'],
]);

it('names paddle with a link and lists every way to ask', function () {
    $this->get('/en/refund-policy')
        ->assertOk()
        ->assertSee('href="https://www.paddle.com"', false)
        ->assertSee('Click the chat icon at the top of the page')
        ->assertSee('Use the link in the receipt Paddle emailed you.')
        ->assertSee('Your card details go to Paddle and never reach Akluma.');
});

it('loads the refund policy for a signed-in user', function () {
    $this->actingAs(User::factory()->create())
        ->get('/en/refund-policy')
        ->assertOk()
        ->assertSee('Refund Policy');
});

it('links the refund policy from the footer', function (string $path, string $href) {
    $this->get($path)
        ->assertOk()
        ->assertSee('href="'.url($href).'"', false);
})->with([
    'en' => ['/en/about', '/en/refund-policy'],
    'tr' => ['/tr/hakkinda', '/tr/iade-politikasi'],
    'fr' => ['/fr/a-propos', '/fr/politique-remboursement'],
]);

it('lists the refund policy in the sitemap', function () {
    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertSee(url('/en/refund-policy'), false)
        ->assertSee(url('/tr/iade-politikasi'), false)
        ->assertSee(url('/fr/politique-remboursement'), false);
});

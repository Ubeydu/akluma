<?php

/**
 * The Terms of Service for a site with a paid plan (#978): no line says the whole site is
 * free, and the Premium section links the Pricing page and the Refund Policy.
 */
it('no longer says the whole site is free', function (string $path, string $oldLine) {
    $this->get($path)
        ->assertOk()
        ->assertDontSee($oldLine);
})->with([
    'en intro' => ['/en/terms-of-service', 'The site is free to use.'],
    'en commitment' => ['/en/terms-of-service', 'Akluma is free, and'],
    'tr commitment' => ['/tr/kullanim-kosullari', 'Akluma ücretsizdir'],
    'fr intro' => ['/fr/conditions-utilisation', "L'utilisation du site est gratuite."],
    'fr commitment' => ['/fr/conditions-utilisation', 'Akluma est gratuit, et'],
]);

/**
 * The Pricing link becomes a link only in a browser (#986): it carries data-purchase-href, which
 * activity-heartbeat.js copies into href, so inside the Play app the words stay plain text.
 */
it('describes premium and links the pricing page and refund policy', function (string $path, string $title, string $pricing, string $refund) {
    $content = $this->get($path)
        ->assertOk()
        ->assertSee($title)
        ->assertSee('href="https://www.paddle.com"', false)
        ->assertSee('href="https://www.paddle.com/legal/buyer-terms"', false)
        ->assertSee('href="'.url($refund).'"', false)
        ->getContent();

    preg_match('#<p[^>]*>[^<]*(?:<(?!/p>)[^<]*)*data-purchase-href="[^"]*"(?:[^<]*|<(?!/p>))*</p>#', $content, $paragraph);

    expect($paragraph)->not->toBeEmpty()
        ->and($paragraph[0])->toContain('data-purchase-href="'.url($pricing).'"')
        ->and($paragraph[0])->not->toContain(' href="'.url($pricing).'"');
})->with([
    'en' => ['/en/terms-of-service', 'Premium and Payments', '/en/pricing', '/en/refund-policy'],
    'tr' => ['/tr/kullanim-kosullari', 'Premium ve Ödemeler', '/tr/fiyatlar', '/tr/iade-politikasi'],
    'fr' => ['/fr/conditions-utilisation', 'Premium et paiements', '/fr/tarifs', '/fr/politique-remboursement'],
]);

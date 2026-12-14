<?php

/**
 * The Privacy Policy names Paddle among the third parties (#978), so a buyer and Paddle's
 * domain reviewer see who handles payments and what it receives.
 */
it('names paddle as the payment company in every language', function (string $path, string $line) {
    $this->get($path)
        ->assertOk()
        ->assertSee('Paddle (paddle.com)')
        ->assertSee($line);
})->with([
    'en' => ['/en/privacy-policy', 'Your card details go to Paddle and never reach Akluma.'],
    'tr' => ['/tr/gizlilik-politikasi', "Kart bilgilerin Paddle'a gider ve Akluma'ya hiç ulaşmaz."],
    'fr' => ['/fr/politique-confidentialite', "Vos données de carte vont à Paddle et n'arrivent jamais chez Akluma."],
]);

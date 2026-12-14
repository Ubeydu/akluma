<?php

/**
 * The legal pages and the first two creation pages name themselves in the browser tab and in
 * link previews (#271, done inside #1058). Before, their whole title was the site name.
 * The title goes through @section, which escapes it, so assertSee keeps its default escaping.
 */
it('titles the page with its own name before the site name', function (string $path, string $title) {
    $content = $this->get($path)
        ->assertOk()
        ->assertSee('<meta property="og:title" content="'.e($title).'">', false)
        ->getContent();

    preg_match('#<title>\s*(.*?)\s*</title>#s', $content, $tag);

    expect($tag[1] ?? null)->toBe(e($title));
})->with([
    'privacy en' => ['/en/privacy-policy', 'Privacy Policy - Akluma: Savings Tracker'],
    'privacy fr' => ['/fr/politique-confidentialite', "Politique de confidentialité - Akluma: Suivi d'Épargne"],
    'privacy tr' => ['/tr/gizlilik-politikasi', 'Gizlilik Politikası - Akluma: Akıllı Kumbara'],
    'terms en' => ['/en/terms-of-service', 'Terms of Service - Akluma: Savings Tracker'],
    'terms fr' => ['/fr/conditions-utilisation', "Conditions d'utilisation - Akluma: Suivi d'Épargne"],
    'terms tr' => ['/tr/kullanim-kosullari', 'Hizmet Koşulları - Akluma: Akıllı Kumbara'],
    'refund en' => ['/en/refund-policy', 'Refund Policy - Akluma: Savings Tracker'],
    'refund fr' => ['/fr/politique-remboursement', "Politique de remboursement - Akluma: Suivi d'Épargne"],
    'refund tr' => ['/tr/iade-politikasi', 'İade Politikası - Akluma: Akıllı Kumbara'],
    'choose-type en' => ['/en/create-piggy-bank/choose-type', 'Create Piggy Bank - Akluma: Savings Tracker'],
    'choose-type fr' => ['/fr/creer-tirelire/choisir-type', "Créer une tirelire - Akluma: Suivi d'Épargne"],
    'choose-type tr' => ['/tr/kumbara-olustur/tur-sec', 'Kumbara Oluştur - Akluma: Akıllı Kumbara'],
    'step 1 en' => ['/en/create-piggy-bank/step-1', 'Create Piggy Bank - Akluma: Savings Tracker'],
    'step 1 fr' => ['/fr/creer-tirelire/etape-1', "Créer une tirelire - Akluma: Suivi d'Épargne"],
    'step 1 tr' => ['/tr/kumbara-olustur/adim-1', 'Kumbara Oluştur - Akluma: Akıllı Kumbara'],
]);

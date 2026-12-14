<?php

// ──────────────────────────────────────────────────
// Usage Records section (#434), naming Plausible (#740)
// ──────────────────────────────────────────────────

it('shows the usage records section with Plausible in English', function () {
    app()->setLocale('en');

    $this->get('/en/privacy-policy')
        ->assertOk()
        ->assertSee('Usage Records')
        ->assertSee('use Plausible Analytics, which sets no cookies')
        ->assertSee('Plausible is hosted in the EU')
        ->assertDontSee('No outside analytics service is involved');
});

it('shows the usage records section with Plausible in Turkish', function () {
    app()->setLocale('tr');

    $this->get('/tr/gizlilik-politikasi')
        ->assertOk()
        ->assertSee('Kullanım Kayıtları')
        ->assertSee('gördüğün sayfalar Plausible Analytics kullanır. Plausible çerez kullanmaz.')
        ->assertSee('Plausible AB&#039;de barındırılır', false)
        ->assertDontSee('Herhangi bir dış analiz servisi kullanılmıyor');
});

it('shows the usage records section with Plausible in French', function () {
    app()->setLocale('fr');

    $this->get('/fr/politique-confidentialite')
        ->assertOk()
        ->assertSee('Données d&#039;utilisation', false)
        ->assertSee('utilisent Plausible Analytics, qui ne dépose aucun cookie')
        ->assertSee('Plausible est hébergé dans l&#039;UE', false)
        ->assertDontSee('Aucun service d&#039;analyse externe n&#039;est utilisé', false);
});

// ──────────────────────────────────────────────────
// Income (#76): named as optional, per period and per currency
// ──────────────────────────────────────────────────

it('names income by period and currency in the English collected-data paragraph', function () {
    app()->setLocale('en');

    $this->get('/en/privacy-policy')
        ->assertOk()
        ->assertSee('I also store your income per period (weekly, monthly or yearly) and per currency');
});

it('names income by period and currency in the Turkish collected-data paragraph', function () {
    app()->setLocale('tr');

    $this->get('/tr/gizlilik-politikasi')
        ->assertOk()
        ->assertSee('dönem (haftalık, aylık veya yıllık) ve para birimi bazında gelirini de saklıyorum');
});

it('names income by period and currency in the French collected-data paragraph', function () {
    app()->setLocale('fr');

    $this->get('/fr/politique-confidentialite')
        ->assertOk()
        ->assertSee('j&#039;enregistre aussi votre revenu par période (hebdomadaire, mensuel ou annuel) et par devise', false);
});

// ──────────────────────────────────────────────────
// Uploaded pictures (#770): Tigris named, its 7-day purge, and Fly.io no longer "all"
// ──────────────────────────────────────────────────

it('names Tigris and its purge window in English', function () {
    app()->setLocale('en');

    $this->get('/en/privacy-policy')
        ->assertOk()
        ->assertSee('Tigris: stores the pictures you upload to Akluma.')
        ->assertSee('except uploaded pictures, which are stored by Tigris')
        ->assertSee('Deleted pictures are purged from Tigris within 7 days.');
});

it('names Tigris and its purge window in Turkish', function () {
    app()->setLocale('tr');

    $this->get('/tr/gizlilik-politikasi')
        ->assertOk()
        ->assertSee('Tigris: Akluma&#039;ya yüklediğin resimleri saklar.', false)
        ->assertSee('Yüklediğin resimler dışında tüm verilerin orada tutulur.')
        ->assertSee('Silinen resimler 7 gün içinde Tigris&#039;ten tamamen temizlenir.', false);
});

it('names Tigris and its purge window in French', function () {
    app()->setLocale('fr');

    $this->get('/fr/politique-confidentialite')
        ->assertOk()
        ->assertSee('stocke les images que vous envoyez dans Akluma.')
        ->assertSee('sauf les images que vous envoyez, stockées par Tigris')
        ->assertSee('Les images supprimées sont définitivement effacées chez Tigris sous 7 jours.');
});

it('describes how uploaded pictures are secured in every locale', function (string $locale, string $url, string $sentence) {
    app()->setLocale($locale);

    $this->get($url)
        ->assertOk()
        ->assertSee($sentence, false);
})->with([
    ['en', '/en/privacy-policy', 'Tigris encrypts them while they travel and while they are stored'],
    ['tr', '/tr/gizlilik-politikasi', 'Tigris resimleri hem aktarılırken hem de saklanırken şifreler.'],
    ['fr', '/fr/politique-confidentialite', 'Tigris les chiffre pendant leur transfert et pendant leur stockage'],
]);

// ──────────────────────────────────────────────────
// Account deletion (#527): a shared piggy bank keeps the deleted account's name
// ──────────────────────────────────────────────────

it('says a shared piggy bank keeps a deleted account\'s name in every locale', function (string $locale, string $url, string $sentence) {
    app()->setLocale($locale);

    $this->get($url)
        ->assertOk()
        ->assertSee($sentence, false);
})->with([
    ['en', '/en/privacy-policy', 'If you were in a shared piggy bank, its other members keep seeing your name in its history.'],
    ['tr', '/tr/gizlilik-politikasi', 'Ortak bir kumbaradaydıysan, diğer üyeler kumbaranın geçmişinde adını görmeye devam eder.'],
    ['fr', '/fr/politique-confidentialite', 'Si vous faisiez partie d&#039;une tirelire partagée, ses autres membres continuent de voir votre nom dans son historique.'],
]);

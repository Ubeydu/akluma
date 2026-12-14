<?php

/**
 * The English welcome page's title, description and opening paragraph say that Akluma is
 * free, use the words "savings goal", say what the account gives and name the Android app
 * (#1058). ChatGPT reads the title and description, so they carry all four facts.
 */
it('names free, savings goal, the account and Android in the English title and description', function () {
    $description = 'Free savings goal tracker in your browser, with an Android app. Set a goal, get a saving plan and email reminders. One free account on phone and computer.';

    $this->get('/en')
        ->assertOk()
        ->assertSee('<title>Free Savings Goal Tracker, Online and on Android - Akluma: Savings Tracker</title>', false)
        ->assertSee('<meta name="description" content="'.$description.'">', false)
        ->assertSee('<meta property="og:description" content="'.$description.'">', false)
        ->assertSee('It is free for up to 10 savings goals at a time.');
});

it('keeps the English description short enough to be shown whole', function () {
    expect(mb_strlen(__('welcome_meta_description', [], 'en')))->toBeLessThanOrEqual(155)
        ->and(__('welcome_meta_description', [], 'en'))->not->toContain('"');
});

it('gives pages without a description of their own the same English description', function (string $path) {
    $description = __('welcome_meta_description', [], 'en');

    expect(__('default_meta_description', [], 'en'))->toBe($description);

    $this->get($path)
        ->assertOk()
        ->assertSee('<meta name="description" content="'.$description.'">', false)
        ->assertSee('<meta property="og:description" content="'.$description.'">', false);
})->with([
    'sign-in' => ['/en/login'],
    'privacy' => ['/en/privacy-policy'],
    'choose-type' => ['/en/create-piggy-bank/choose-type'],
]);

it('leaves the French welcome title as it was', function () {
    $this->get('/fr')
        ->assertOk()
        ->assertSee("<title>Atteignez Vos Objectifs d'Épargne - Akluma: Suivi d'Épargne</title>", false);
});

/**
 * The Turkish page keeps "kumbara" and adds "birikim hedefi" and "uygulama" beside it (#1060).
 */
it('names birikim hedefi, uygulama and kumbara in the Turkish title and description', function () {
    $description = 'Ücretsiz birikim hedefi uygulaması. Kumbara oluştur, planla biriktir, hatırlatmalar e-postana gelsin. Telefonda ve bilgisayarda aynı hesap. Android uygulaması da var.';

    expect(__('default_meta_description', [], 'tr'))->toBe($description);

    $this->get('/tr')
        ->assertOk()
        ->assertSee('<title>Ücretsiz Birikim Hedefi Uygulaması, Web ve Android - Akluma: Akıllı Kumbara</title>', false)
        ->assertSee('<meta name="description" content="'.$description.'">', false)
        ->assertSee('Aynı anda 10 birikim hedefine kadar ücretsiz.')
        ->assertDontSee('Para biriktirme aracı ile hedeflerine ulaş.');
});

/**
 * Two Turkish descriptions predated Premium and said the whole site or Statistics was free (#1060).
 */
it('describes what is free today on the Turkish About and Statistics pages', function (string $path, string $description, string $oldLine) {
    $this->get($path)
        ->assertOk()
        ->assertSee('<meta name="description" content="'.$description.'">', false)
        ->assertDontSee($oldLine);
})->with([
    'about' => ['/tr/hakkinda', 'Akluma, hedef belirleyerek para biriktirmenin kolay yolu. İlerlemeni takip et, hatırlatmalarla birikim gününü kaçırma. Kumbaralar ve hatırlatmalar ücretsiz.', 'Tamamen ücretsiz'],
    'statistics' => ['/tr/istatistikler', 'Kumbaralarına eklediğin ve çektiğin parayı haftalık, aylık ya da yıllık grafiklerle gör.', 'grafiklerle gör. Şimdilik ücretsiz.'],
]);

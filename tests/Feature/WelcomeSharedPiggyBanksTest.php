<?php

use App\Models\User;

/**
 * The shared piggy banks showcase on the welcome page (#952). Assertions pin the literal text a
 * visitor reads in each locale, like WelcomeAuditCopyTest, so a lost translation fails here. The
 * claims rest on #576 (the member cap comes from PiggyBank::MAX_MEMBERS) and the badge and its
 * note on the #951 catalogue.
 */
it('shows the save together section in each locale', function (string $locale, array $texts) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSeeInOrder($texts);
})->with([
    'en' => ['en', [
        'Save Together',
        'Share a classic piggy bank with your partner, family or friends. Save for your home, a group gift or a trip, all in one place.',
        'Send a link to invite someone. Up to 5 people can join.',
        'Everyone sees who put in what.',
        'The money stays in each person\'s own account. Akluma only keeps track.',
        'Joining is free.',
    ]],
    'fr' => ['fr', [
        'Épargnez à Plusieurs',
        'Partagez une tirelire classique avec votre conjoint, votre famille ou vos amis. Épargnez pour la maison, un cadeau commun ou un voyage, au même endroit.',
        'Envoyez un lien pour inviter quelqu\'un. Jusqu\'à 5 personnes peuvent rejoindre la tirelire.',
        'Chacun voit qui a mis combien.',
        'L\'argent reste sur le compte de chacun. Akluma ne fait que tenir le compte.',
        'Rejoindre une tirelire est gratuit.',
    ]],
    'tr' => ['tr', [
        'Birlikte Biriktir',
        'Klasik bir kumbarayı eşinle, ailenle ya da arkadaşlarınla paylaş. Ev için, ortak bir hediye ya da bir tatil için tek yerde biriktirin.',
        'Birini davet etmek için bir bağlantı gönder. En fazla 5 kişi katılabilir.',
        'Herkes kimin ne kadar koyduğunu görür.',
        'Para herkesin kendi hesabında kalır. Akluma sadece kaydını tutar.',
        'Katılmak ücretsiz.',
    ]],
]);

it('shows three phone captures of a shared piggy bank in the page\'s own language', function (string $locale, array $alts) {
    $response = $this->get("/{$locale}")->assertOk();

    foreach ([0, 1, 2] as $frame) {
        $response->assertSee("images/welcome/shared-{$frame}-{$locale}.webp");
        expect(public_path("images/welcome/shared-{$frame}-{$locale}.webp"))->toBeFile();
    }

    $response->assertSeeInOrder($alts);
})->with([
    'en' => ['en', ['A shared classic piggy bank for a summer trip, with the amount saved and the amount left', 'The sharing card with the owner and two people who joined', 'How much each person put in, and the latest deposits with their names']],
    'fr' => ['fr', ['Une tirelire classique partagée pour des vacances, avec le montant épargné et le montant restant', 'La carte de partage avec la propriétaire et les deux personnes qui l\'ont rejointe', 'Ce que chaque personne a mis, et les derniers ajouts avec leur nom']],
    'tr' => ['tr', ['Yaz tatili için ortak bir klasik kumbara, biriken ve kalan tutarla', 'Sahibi ve katılan iki kişiyle paylaşım kartı', 'Her kişinin ne kadar koyduğu ve isimleriyle son eklenen paralar']],
]);

it('lists shared piggy banks in Why Akluma, after Save Your Way', function (string $locale, array $texts) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSeeInOrder($texts);
})->with([
    'en' => ['en', ['Why Akluma?', 'Save Your Way', 'Share a Piggy Bank', 'Save toward one goal with your partner or friends, each from your own account.', 'Global Currency Support']],
    'fr' => ['fr', ['Pourquoi Choisir Akluma ?', 'Épargnez à Votre Façon', 'Partagez une Tirelire', 'Épargnez pour un même objectif avec votre conjoint ou vos amis, chacun depuis son propre compte.']],
    'tr' => ['tr', ['Neden Akluma?', 'Kendi Yöntemini Seç', 'Kumbaranı Paylaş', 'Eşinle ya da arkadaşlarınla aynı hedef için biriktir, herkes kendi hesabından.']],
]);

it('shows the tier badge on the section and on the Why Akluma row', function () {
    expect(substr_count($this->get('/en')->assertOk()->getContent(), 'Early access'))->toBe(2);
});

it('places the section between Two Ways to Save and Why Akluma', function () {
    $this->get('/en')
        ->assertOk()
        ->assertSeeInOrder(['Two Ways to Save', 'Save Together', 'Why Akluma?']);
});

it('shows the Early access badge and the free-for-now note before launch', function (string $locale, string $badge, string $note) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee($badge)
        ->assertSee($note);
})->with([
    'en' => ['en', 'Early access', 'Sharing is a Premium feature. It\'s free for now. It will join Premium later.'],
    'fr' => ['fr', 'Accès anticipé', 'Le partage est une fonctionnalité Premium. Il est gratuit pour l\'instant. Il rejoindra Premium plus tard.'],
    'tr' => ['tr', 'Erken erişim', 'Paylaşım bir Premium özelliğidir. Şimdilik ücretsiz. Daha sonra Premium\'a katılacak.'],
]);

it('shows the Premium badge and the launch note after launch', function () {
    config()->set('features.premium_enforced', true);

    $this->get('/en')
        ->assertOk()
        ->assertDontSee('Early access')
        ->assertSee('Inviting people is a Premium feature. Joining is free, so the people you invite don\'t need Premium.');
});

it('drops the badge and the note when invites move to free', function () {
    config()->set('features.tiers.shared_piggy_bank_invites', 'free');

    $this->get('/en')
        ->assertOk()
        ->assertSee('Save Together')
        ->assertDontSee('Early access')
        ->assertDontSee('Sharing is a Premium feature.');
});

/*
 * The way to Premium's plans under the Save Together note (#1031), for guests and users
 * without Premium while selling; a user with Premium reads the card as before.
 */
it('links guests and free users to the plans under the Save Together note', function (bool $signedIn) {
    config()->set('features.premium_enforced', true);
    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    $content = $this->get('/en')->assertOk()->getContent();
    $card = substr($content, strpos($content, 'Save Together'));

    expect($card)->toMatch('#Joining is free, so the people you invite don&\#039;t need Premium\.</p>\s*<a data-purchase href="'.preg_quote(localizedRoute('localized.pricing'), '#').'"[^>]*>\s*See Premium plans#');
})->with(['guest' => false, 'free user' => true]);

it('shows a user with Premium the Save Together card without the link', function () {
    config()->set('features.premium_enforced', true);
    $this->actingAs(User::factory()->withPremium()->create());

    $this->get('/en')->assertOk()
        ->assertSee('Save Together')
        ->assertDontSee('See Premium plans');
});

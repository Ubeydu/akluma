<?php

/**
 * Copy from the welcome page first-time visitor audit (#546). Every assertion pins the literal
 * text a visitor reads in that locale, never __('key'), so a lost or drifted translation fails
 * here instead of quietly rendering the key name or the English fallback on the French and
 * Turkish pages. The proposed text of record is dev-notes/welcome-audit-546/strings.csv.
 */
it('says up front that there is no bank connection and what stays private (C1)', function (string $locale, string $subtext, string $privacy) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee($subtext)
        ->assertSee($privacy);
})->with([
    'en' => ['en', 'Free plan • No credit card needed • No bank connection', 'Akluma never connects to your bank and never sells your information. Your money stays wherever you keep it. Only your plan is stored here. Delete your account whenever you like.'],
    'fr' => ['fr', 'Offre gratuite • Sans carte de crédit • Sans connexion bancaire', 'Akluma n\'est pas relié à votre banque et ne vend jamais vos informations. Votre argent reste là où il est. Ici, il n\'y a que votre plan. Vous pouvez supprimer votre compte à tout moment.'],
    'tr' => ['tr', 'Ücretsiz plan • Kredi kartı gerekmez • Banka bağlantısı gerekmez', 'Akluma bankana bağlanmaz ve bilgilerini asla satmaz. Paran olduğu yerde kalır. Burada sadece planın tutulur. Hesabını istediğin zaman silebilirsin.'],
]);

it('describes the classic piggy bank as a record, not a place money is held (C2)', function (string $locale, string $description, string $bullet) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee($description)
        ->assertSee($bullet);
})->with([
    'en' => ['en', 'No schedule, no pressure. Put money aside when you want and take it back when you need it. Akluma only keeps track.', 'Log what you put in and take out, any time'],
    'fr' => ['fr', 'Pas de calendrier, pas de pression. Mettez de côté quand vous voulez, reprenez quand vous en avez besoin. Akluma ne fait que tenir le compte.', 'Notez ce que vous ajoutez et ce que vous retirez, à tout moment'],
    'tr' => ['tr', 'Plan yok, baskı yok. İstediğin zaman kenara koy, ihtiyacın olunca geri al. Akluma sadece kaydını tutar.', 'Eklediğin ve çektiğin parayı istediğin zaman kaydet'],
]);

it('spells out both directions of the calculation and scopes the finish date to scheduled plans (C3)', function (string $locale, string $bullet, string $progress) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee($bullet)
        ->assertSee($progress);
})->with([
    'en' => ['en', 'Pick a date and Akluma works out how much to save each time, or enter an amount and it tells you when you will get there', 'See how close you are and how much is left. On a scheduled plan, you also see the finish date.'],
    'fr' => ['fr', 'Choisissez une date et Akluma calcule combien épargner à chaque échéance, ou entrez un montant et il vous donne la date où vous atteindrez votre objectif', 'Voyez où vous en êtes et ce qu\'il vous reste à épargner. Avec un plan d\'épargne, vous voyez aussi la date de fin.'],
    'tr' => ['tr', 'Bir tarih seç, Akluma her seferinde ne kadar biriktirmen gerektiğini hesaplasın; ya da bir tutar gir, hedefe ulaşacağın tarihi göstersin', 'Hedefine ne kadar yaklaştığını ve ne kadar kaldığını gör. Planlı kumbarada bitiş tarihini de görürsün.'],
]);

it('says when the reminder email arrives and that it can be switched off (C9)', function (string $locale, string $bullet) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee($bullet);
})->with([
    'en' => ['en', 'Get an email at 9 in the morning, your local time, on each saving day. Switch it off any time.'],
    'fr' => ['fr', 'Recevez un e-mail à 9 h du matin, heure locale, à chaque échéance. Vous pouvez le désactiver à tout moment.'],
    'tr' => ['tr', 'Her birikim gününde sabah 9\'da, kendi saatine göre bir e-posta al. İstediğin zaman kapatabilirsin.'],
]);

it('walks a visitor through the three steps between the hero and the use cases (C4)', function (string $locale, string $heading, array $steps) {
    $response = $this->get("/{$locale}")->assertOk()->assertSee($heading);

    foreach ($steps as $step) {
        $response->assertSee($step);
    }
})->with([
    'en' => ['en', 'How It Works', ['Name your goal and the amount you need.', 'Choose a finish date, or how much you can put aside each week or month. Akluma works out the rest.', 'On each saving day you get an email. Put aside what you can, then add it in Akluma. It counts toward your plan.']],
    'fr' => ['fr', 'Comment ça marche ?', ['Donnez un nom à votre objectif et indiquez le montant à atteindre.', 'Choisissez une date de fin, ou combien vous pouvez mettre de côté chaque semaine ou chaque mois. Akluma calcule le reste.', 'Chaque jour d\'épargne, vous recevez un e-mail. Mettez de côté ce que vous pouvez, puis ajoutez-le dans Akluma. Akluma en tient compte dans votre plan.']],
    'tr' => ['tr', 'Nasıl Çalışır?', ['Hedefine bir isim ver ve ne kadar gerektiğini yaz.', 'Bir bitiş tarihi seç, ya da her hafta veya her ay ne kadar kenara koyabileceğini gir. Gerisini Akluma hesaplar.', 'Her birikim gününde bir e-posta alırsın. Ne ayırabildiysen kenara koy, sonra Akluma\'ya ekle. Akluma onu planına işler.']],
]);

/**
 * Laravel renders the raw key name wherever a locale lacks it, so every key the audit added
 * must exist in all three files. English needs a real entry too: these keys are slugs, not
 * sentences, so there is nothing sensible to fall back to.
 */
it('ships every new welcome audit key in all three locales', function (string $key) {
    foreach (['en', 'fr', 'tr'] as $locale) {
        $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

        expect($strings)->toHaveKey($key);
        expect($strings[$key])->not->toBe('');
    }
})->with([
    'how_it_works_heading',
    'how_it_works_step_1',
    'how_it_works_step_2',
    'how_it_works_step_3',
    'feature_plans_change_title',
    'feature_plans_change_desc',
    'feature_install_title',
    'feature_install_desc',
    'feature_income_share_title',
    'feature_income_share_desc',
    'use_cases_caption',
    'footer_founder_line',
    'footer_founder_link_text',
    'google_play_badge_alt',
    'welcome_screenshot_dashboard_alt',
    'welcome_screenshot_piggy_banks_alt',
    'welcome_screenshot_schedule_alt',
]);

it('tells a visitor a missed day or a tighter month does not break the plan (C5)', function (string $locale, string $title, string $description) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee($title)
        ->assertSee($description);
})->with([
    'en' => ['en', 'Plans Can Change', 'Missed a saving day? Mark it later. Saving less for a while? Change the amount and Akluma reworks the plan. You can also pause and pick it up again.'],
    'fr' => ['fr', 'Votre Plan Peut Changer', 'Un jour d\'épargne manqué ? Marquez-le plus tard. Vous épargnez moins pendant un temps ? Changez le montant et Akluma refait le plan. Vous pouvez aussi faire une pause et reprendre.'],
    'tr' => ['tr', 'Planın Değişebilir', 'Bir birikim gününü kaçırdın mı? Sonradan işaretle. Bir süre daha az mı biriktireceksin? Tutarı değiştir, Akluma planı yeniden hesaplar. İstersen duraklatıp sonra devam et.'],
]);

it('says the app works in a browser on any device and names Google Play for Android (C7)', function (string $locale, string $title, string $description) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee($title)
        ->assertSee($description);
})->with([
    'en' => ['en', 'On Your Phone or Computer', 'Works in any web browser, on your phone or your computer. Android users can also get the app on Google Play.'],
    'fr' => ['fr', 'Sur Votre Téléphone ou Votre Ordinateur', 'Fonctionne dans n\'importe quel navigateur, sur téléphone comme sur ordinateur. Sur Android, l\'application est aussi disponible sur Google Play.'],
    'tr' => ['tr', 'Telefonunda ve Bilgisayarında', 'Telefonda da bilgisayarda da her tarayıcıda çalışır. Android kullanıyorsan uygulamayı Google Play\'den de indirebilirsin.'],
]);

it('tells a visitor where to enter an income and what the percentage buys them (C7b)', function (string $locale, string $title, string $description) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee($title)
        ->assertSee($description);
})->with([
    'en' => ['en', 'Know What You Can Afford', 'Enter your income on your profile page. Every saving amount then also shows as a percentage of it. You see whether a plan fits before you start.'],
    'fr' => ['fr', 'Épargnez Selon Vos Moyens', 'Indiquez vos revenus sur votre page de profil. Chaque montant à épargner s\'affiche alors aussi en pourcentage de vos revenus. Vous voyez si un plan est réaliste avant de commencer.'],
    'tr' => ['tr', 'Bütçene Göre Biriktir', 'Gelirini profil sayfanda gir. Her birikim tutarı gelirinin yüzdesi olarak da görünür. Bir planın sana uyup uymadığını başlamadan önce görürsün.'],
]);

it('says a visitor can save for several goals at once and that a vault sums them (C8)', function (string $locale, string $caption) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee($caption);
})->with([
    'en' => ['en', 'Save for several things at once. Each goal gets its own piggy bank, and a vault shows what they add up to.'],
    'fr' => ['fr', 'Épargnez pour plusieurs choses à la fois. Chaque objectif a sa propre tirelire, et un coffre-fort affiche leur total.'],
    'tr' => ['tr', 'Aynı anda birden fazla şey için biriktir. Her hedefin kendi kumbarası olur, kasa ise toplamını gösterir.'],
]);

it('carries the founder commitment above the footer with a link to the About page (C11)', function (string $locale, string $line, string $linkText, string $aboutPath) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee($line)
        ->assertSee($linkText)
        ->assertSee("/{$locale}/{$aboutPath}\"", false);
})->with([
    'en' => ['en', 'I built Akluma and I stand behind it. I keep it online, keep your data safe, and fix problems as they are found.', 'Ubeydullah, founder. Read more.', 'about'],
    'fr' => ['fr', 'J\'ai créé Akluma et j\'en réponds. Je veille à ce qu\'il reste en ligne, je protège vos données et je corrige les problèmes dès qu\'ils apparaissent.', 'Ubeydullah, fondateur. En savoir plus.', 'a-propos'],
    'tr' => ['tr', 'Akluma\'yı ben geliştirdim ve arkasındayım. Uygulamayı ayakta tutmak, verilerini korumak ve çıkan sorunları gidermek benim sorumluluğum.', 'Ubeydullah, kurucu. Devamını oku.', 'hakkinda'],
]);

it('shows the Google Play badge in the hero and the closing band, linked to the listing (C12)', function (string $locale, string $alt) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee("images/google-play-badge-{$locale}.png")
        ->assertSee($alt)
        ->assertSee('https://play.google.com/store/apps/details?id=com.akluma.app&referrer=utm_source%3Dakluma.com%26utm_medium%3Dwelcome_hero')
        ->assertSee('https://play.google.com/store/apps/details?id=com.akluma.app&referrer=utm_source%3Dakluma.com%26utm_medium%3Dwelcome_closing')
        ->assertSee('Google Play and the Google Play logo are trademarks of Google LLC.');
})->with([
    'en' => ['en', 'Get it on Google Play'],
    'fr' => ['fr', 'Disponible sur Google Play'],
    'tr' => ['tr', 'Google Play\'den indirin'],
]);

it('shows three product screenshots in the page\'s own language, loaded lazily (F1)', function (string $locale, array $alts) {
    $response = $this->get("/{$locale}")->assertOk();

    foreach (['dashboard', 'piggy-banks', 'schedule'] as $screen) {
        $response->assertSee("images/welcome/{$screen}-{$locale}.webp");
    }

    foreach ($alts as $alt) {
        $response->assertSee($alt);
    }

    // Three here and three in the Save Together row (#952)
    expect(substr_count($response->getContent(), 'loading="lazy"'))->toBe(6);
})->with([
    'en' => ['en', ['The Akluma dashboard with savings goals by currency and the next saving days', 'A list of piggy banks with progress, amount saved and goal date', 'A saving schedule with each saving day and a box to mark it saved']],
    'fr' => ['fr', ['Le tableau de bord Akluma avec les objectifs d\'épargne par devise et les prochaines échéances', 'La liste des tirelires avec leur progression, le montant épargné et la date d\'objectif', 'Un programme d\'épargne avec chaque échéance et une case pour la marquer comme épargnée']],
    'tr' => ['tr', ['Akluma panelinde para birimine göre birikim hedefleri ve yaklaşan birikim günleri', 'İlerleme, biriken tutar ve hedef tarihiyle kumbara listesi', 'Her birikim günü ve biriktirildi olarak işaretleme kutusuyla bir birikim programı']],
]);

/**
 * The badge must not show inside the Android app. The hiding runs in JavaScript, which a
 * feature test cannot execute, so this guards the two halves of the wiring: the heartbeat
 * script still hides every [data-hide-in-twa] element, and the welcome page still marks
 * both badges and the trademark line with it.
 */
it('keeps the in-app hiding hook wired between the heartbeat script and the welcome page', function () {
    $script = file_get_contents(resource_path('js/activity-heartbeat.js'));
    $view = file_get_contents(resource_path('views/welcome.blade.php'));

    expect($script)->toContain("querySelectorAll('[data-hide-in-twa]')");
    expect($script)->toContain("window.matchMedia('(display-mode: standalone)').matches");
    expect(substr_count($view, 'data-hide-in-twa'))->toBe(3);
});

<?php

/*
 * Classic piggy banks gained an optional email reminder in #680, so the welcome page stopped
 * tying reminders to the scheduled plan alone (#844). The literal text is pinned per locale
 * because French and Turkish were written for their readers rather than translated, and a
 * key-only check would pass on any value.
 */

dataset('welcome classic reminder copy', [
    'english' => ['en', [
        'two_ways_classic_bullet_3' => 'Watch your total grow over time',
        'two_ways_classic_bullet_4' => "Want a nudge? Get an email at 9 in the morning, every week or every month. It's up to you.",
        'feature_reminders_desc' => "Get an email when it's time to save. With a plan, it comes on each saving day. With a classic piggy bank, you pick the day.",
        'feature_flexible_desc' => 'Save with a plan, or go classic and add money whenever you want. You can get email reminders with either one.',
    ], [
        'Automatic email reminders on your saving days; stay consistent without thinking about it',
        'Follow a saving schedule with reminders, or go classic and add money whenever you want; your call',
    ]],
    'french' => ['fr', [
        'two_ways_classic_bullet_3' => 'Regardez votre total grandir au fil du temps',
        'two_ways_classic_bullet_4' => "Besoin d'un coup de pouce ? Recevez un e-mail à 9 h, chaque semaine ou chaque mois. C'est vous qui choisissez.",
        'feature_reminders_desc' => "Recevez un e-mail quand c'est le moment d'épargner. Avec un plan, il arrive à chaque échéance. Avec une tirelire classique, c'est vous qui choisissez le jour.",
        'feature_flexible_desc' => "Épargnez avec un plan, ou optez pour la tirelire classique et ajoutez de l'argent quand vous voulez. Les rappels par e-mail marchent avec les deux.",
    ], [
        'Des rappels automatiques par e-mail à chaque échéance ; restez régulier sans y penser',
        "Suivez un plan d'épargne avec des rappels, ou optez pour la tirelire classique et ajoutez de l'argent quand vous voulez",
    ]],
    'turkish' => ['tr', [
        'two_ways_classic_bullet_3' => 'Toplam birikiminin zamanla büyümesini izle',
        'two_ways_classic_bullet_4' => "Hatırlatılmak ister misin? Her hafta ya da her ay sabah 9'da e-posta al. Seçim senin.",
        'feature_reminders_desc' => 'Biriktirme zamanı gelince e-posta al. Planlı kumbarada her birikim gününde gelir. Klasik kumbarada günü sen seçersin.',
        'feature_flexible_desc' => 'Planlı biriktir ya da klasik kumbarayla istediğin zaman para ekle. E-posta hatırlatmaları ikisinde de var.',
    ], [
        'Birikim günlerinde otomatik e-posta hatırlatıcıları; düşünmene gerek kalmadan düzenli biriktir',
        'Planlı biriktir ve hatırlatıcılarla takip et, ya da klasik kumbarayla istediğin zaman para ekle; tercih senin',
    ]],
]);

it('carries the classic reminder copy in each locale', function (string $locale, array $expected) {
    app()->setLocale($locale);

    foreach ($expected as $key => $text) {
        expect(__($key))->toBe($text);
    }
})->with('welcome classic reminder copy');

it('shows the reminder bullet fourth in the classic column and both reworded cards', function (string $locale, array $expected) {
    $this->get("/{$locale}")
        ->assertOk()
        ->assertSeeInOrder([
            $expected['two_ways_classic_bullet_3'],
            $expected['two_ways_classic_bullet_4'],
            $expected['feature_reminders_desc'],
            $expected['feature_flexible_desc'],
        ]);
})->with('welcome classic reminder copy');

it('no longer ties reminders to the scheduled plan alone', function (string $locale, array $expected, array $retired) {
    $response = $this->get("/{$locale}")->assertOk();

    foreach ($retired as $text) {
        $response->assertDontSee($text);
    }
})->with('welcome classic reminder copy');

it('uses no dash between clauses in the classic reminder copy', function (string $locale, array $expected) {
    foreach ($expected as $text) {
        expect($text)->not->toContain('—')->not->toContain('–');
    }
})->with('welcome classic reminder copy');

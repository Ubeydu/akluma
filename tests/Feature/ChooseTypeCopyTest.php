<?php

use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * The type picker is the first screen of the creation flow, often straight after the
 * welcome page, so its copy explains what a piggy bank is before asking for a choice (#594).
 * The literal text is pinned per locale because French and Turkish were written for their
 * readers rather than translated, and a key-only check would pass on any value.
 */

dataset('choose type copy', [
    'english' => ['en', [
        'choose_type_intro' => 'A piggy bank helps you save for something. You keep your money wherever you like, and you record what you put aside here.',
        'classic_piggy_bank_choice_description' => "Just like a real piggy bank. Put money in whenever you can, as much as you like. You can add a target and a date to aim for, or neither. When you're happy with what you've saved, take it all out. You can also get an email reminder to save.",
        'scheduled_piggy_bank_choice_description' => 'Tell us how much you want to save and by when. We work out how much to put aside and how often, and we email you a reminder on each saving day.',
        'choose_type_note' => 'You can have more than one piggy bank, of either kind. So you can try both.',
    ]],
    'french' => ['fr', [
        'choose_type_intro' => 'Une tirelire vous aide à épargner pour quelque chose. Vous gardez votre argent où vous voulez, et vous notez ici ce que vous mettez de côté.',
        'classic_piggy_bank_choice_description' => "Comme une vraie tirelire. Mettez-y de l'argent quand vous pouvez, autant que vous voulez. Vous pouvez ajouter un objectif et une date visée, ou aucun des deux. Quand la somme vous convient, retirez tout. Vous pouvez aussi recevoir un e-mail pour penser à épargner.",
        'scheduled_piggy_bank_choice_description' => "Dites-nous combien vous voulez épargner et pour quand. Nous calculons combien mettre de côté et à quel rythme, et nous vous envoyons un rappel par e-mail à chaque jour d'épargne.",
        'choose_type_note' => 'Vous pouvez avoir plusieurs tirelires, des deux sortes. Vous pouvez donc essayer les deux.',
    ]],
    'turkish' => ['tr', [
        'choose_type_intro' => 'Kumbaran, bir şey için ne kadar biriktirdiğini takip etmeni sağlar. Paran nerede duruyorsa orada kalır. Sen sadece kenara ayırdığın tutarı buraya yazarsın.',
        'classic_piggy_bank_choice_description' => 'Tıpkı gerçek bir kumbara gibi. Ne zaman fırsat bulursan, istediğin kadar para at. Dilersen bir hedef ve aklındaki bir tarihi ekleyebilirsin. İkisi de şart değil. Biriktirdiğin yeterli gelince hepsini çek. E-postayla hatırlatma da alabilirsin.',
        'scheduled_piggy_bank_choice_description' => 'Ne kadar biriktirmek istediğini ve ne zamana yetişmesi gerektiğini söyle. Hangi aralıklarla ne kadar ayırman gerektiğini Akluma hesaplar. Her birikim gününde de sana e-postayla hatırlatır.',
        'choose_type_note' => 'İki türden de birden fazla kumbara açabilirsin. İkisini de dene, sana uyanla devam et.',
    ]],
]);

it('carries the type picker copy in each locale', function (string $locale, array $expected) {
    app()->setLocale($locale);

    foreach ($expected as $key => $text) {
        expect(__($key))->toBe($text);
    }
})->with('choose type copy');

it('shows the intro, both cards and the note in order on the type picker', function (string $locale, array $expected) {
    $user = User::factory()->create(['preferred_piggy_bank_type' => null, 'language' => $locale]);
    app()->setLocale($locale);

    $response = actingAs($user)->get(localizedRoute('localized.create-piggy-bank.choose-type', [], $locale));

    $response->assertOk()->assertSeeInOrder([
        $expected['choose_type_intro'],
        $expected['classic_piggy_bank_choice_description'],
        $expected['scheduled_piggy_bank_choice_description'],
        $expected['choose_type_note'],
    ]);
})->with('choose type copy');

it('uses no dash between clauses in the type picker copy', function (string $locale, array $expected) {
    foreach ($expected as $text) {
        expect($text)->not->toContain('—')->not->toContain('–');
    }
})->with('choose type copy');

dataset('creation form copy', [
    'english' => ['en', [
        'classic_form_subtitle' => 'Give your piggy bank a name and pick its currency. Then add money whenever you like. A target and a date are optional, and you can set or change them later.',
        'scheduled_switch_to_classic_hint' => 'Would you rather add money when it suits you, without a schedule?',
        'classic_switch_to_scheduled_hint' => 'Want set saving days you tick off one by one?',
    ]],
    'french' => ['fr', [
        'classic_form_subtitle' => "Donnez un nom à votre tirelire et choisissez sa devise. Ensuite, ajoutez de l'argent quand vous voulez. Un objectif et une date sont facultatifs, et vous pouvez les définir ou les modifier plus tard.",
        'scheduled_switch_to_classic_hint' => "Vous préférez ajouter de l'argent quand cela vous convient, sans programme ?",
        'classic_switch_to_scheduled_hint' => "Vous voulez des jours d'épargne fixes à cocher un par un ?",
    ]],
    'turkish' => ['tr', [
        'classic_form_subtitle' => 'Kumbarana bir ad ver ve para birimini seç. Sonra ne zaman istersen para at. Hedef ve tarih koymak zorunda değilsin. İkisini de sonra ekleyebilir veya değiştirebilirsin.',
        'scheduled_switch_to_classic_hint' => 'Takvime bağlı kalmadan, canın istedikçe mi biriktirmek istersin?',
        'classic_switch_to_scheduled_hint' => 'Tek tek işaretleyeceğin sabit birikim günleri mi istersin?',
    ]],
]);

it('carries the creation form subtitle and switch hints in each locale', function (string $locale, array $expected) {
    app()->setLocale($locale);

    foreach ($expected as $key => $text) {
        expect(__($key))->toBe($text)
            ->and($text)->not->toContain('—')->not->toContain('–');
    }
})->with('creation form copy');

it('shows the new subtitle and the plan hint on the classic form', function (string $locale, array $expected) {
    $user = User::factory()->create(['language' => $locale]);
    app()->setLocale($locale);

    actingAs($user)
        ->get(localizedRoute('localized.create-piggy-bank.classic', [], $locale))
        ->assertOk()
        ->assertSee($expected['classic_form_subtitle'])
        ->assertSee($expected['classic_switch_to_scheduled_hint']);
})->with('creation form copy');

it('shows the new classic hint on scheduled step 1', function (string $locale, array $expected) {
    $user = User::factory()->create(['language' => $locale]);
    app()->setLocale($locale);

    actingAs($user)
        ->get(localizedRoute('localized.create-piggy-bank.step-1', [], $locale))
        ->assertOk()
        ->assertSee($expected['scheduled_switch_to_classic_hint']);
})->with('creation form copy');

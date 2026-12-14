<?php

/**
 * Guards the #533 rename of the saving frequency section headings.
 *
 * The two groups split on deposit interval, `['days', 'weeks']` against
 * `['months', 'years']`, and never on how long the plan runs. The old headings called
 * that "Short-term" and "Long-term", which contradicted the "Select your saving
 * frequency" H2 directly above them and was falsifiable in practice: rounding in
 * PickDateCalculationService recomputes the period count per option, so a short-term
 * option can span longer than a long-term one.
 *
 * The keys are semantic slugs rather than English sentences on purpose.
 * dev-notes/codebase-notes/translation-string-conventions.md:59 records that a key which
 * is its own English sentence hides drift, because English renders through the key
 * fallback and a stale key silently becomes the copy.
 */
it('carries the frequency headings in every locale and drops the term wording', function (string $locale, string $frequent, string $infrequent) {
    $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

    expect($strings)->toHaveKey('saving_options_frequent');
    expect($strings['saving_options_frequent'])->toBe($frequent);
    expect($strings)->toHaveKey('saving_options_infrequent');
    expect($strings['saving_options_infrequent'])->toBe($infrequent);

    expect($strings)->not->toHaveKey('Short-term Saving Options');
    expect($strings)->not->toHaveKey('Long-term Saving Options');
})->with([
    'en' => ['en', 'Smaller amounts, more often', 'Larger amounts, less often'],
    'tr' => ['tr', 'Daha küçük tutarlar, daha sık', 'Daha büyük tutarlar, daha seyrek'],
    'fr' => ['fr', 'Petits montants, plus souvent', 'Montants plus élevés, moins souvent'],
]);

/**
 * The Enter saving amount screen holds the saving amount fixed, so every one of its
 * option cards carries the same amount, the same total and the same period count.
 * PiggyBankCreateController::calculateTargetDates() computes $periodsNeeded once and
 * reuses it for days, weeks, months and years, which leaves the target date as the only
 * figure that differs, ordered days < weeks < months < years by construction. The
 * amount-based headings were therefore false on that screen rather than merely vague,
 * and it is the one screen where a duration claim cannot be falsified.
 */
it('carries the completion headings in every locale', function (string $locale, string $sooner, string $later) {
    $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

    expect($strings)->toHaveKey('saving_options_sooner');
    expect($strings['saving_options_sooner'])->toBe($sooner);
    expect($strings)->toHaveKey('saving_options_later');
    expect($strings['saving_options_later'])->toBe($later);
})->with([
    'en' => ['en', 'Reach your goal sooner', 'Reach your goal later'],
    'tr' => ['tr', 'Hedefine daha erken ulaşırsın', 'Hedefine daha geç ulaşırsın'],
    'fr' => ['fr', 'Objectif atteint plus tôt', 'Objectif atteint plus tard'],
]);

/**
 * Each strategy reads the pair that names what actually varies on its own screen. The
 * Pick Date headings are built in a JS template literal that no feature test can render,
 * so the guard reads the source file. The negative assertions are what stop the two
 * screens from being quietly re-merged onto one pair.
 */
it('points Pick Date at the amount headings', function () {
    $source = file_get_contents(base_path('resources/js/pick-date-strategy-frequency-options.js'));

    expect($source)->toContain('saving_options_frequent');
    expect($source)->toContain('saving_options_infrequent');
    expect($source)->not->toContain('saving_options_sooner');
    expect($source)->not->toContain('saving_options_later');
    expect($source)->not->toContain('Short-term Saving Options');
    expect($source)->not->toContain('Long-term Saving Options');
});

it('points Enter saving amount at the completion headings', function () {
    $source = file_get_contents(base_path('resources/views/create-piggy-bank/enter-saving-amount/step-3.blade.php'));

    expect($source)->toContain('saving_options_sooner');
    expect($source)->toContain('saving_options_later');
    expect($source)->not->toContain('saving_options_frequent');
    expect($source)->not->toContain('saving_options_infrequent');
    expect($source)->not->toContain('Short-term Saving Options');
    expect($source)->not->toContain('Long-term Saving Options');
});

/**
 * The two strategies rendered the same heading in different type: Pick Date built it in
 * JS as `text-sm font-semibold text-gray-500 mb-3` while Enter saving amount used
 * `text-md font-medium text-gray-800 mb-4` in Blade, and `text-md` is not a Tailwind
 * utility at all, so that heading fell back to the inherited size.
 */
it('styles the frequency headings identically in both strategies', function (string $path) {
    expect(file_get_contents(base_path($path)))
        ->toContain('text-sm font-semibold text-gray-500 mb-3')
        ->not->toContain('text-md');
})->with([
    'resources/js/pick-date-strategy-frequency-options.js',
    'resources/views/create-piggy-bank/enter-saving-amount/step-3.blade.php',
]);

/**
 * The every-two-weeks card (#1092) sits in the first group on both screens and counts savings
 * instead of a unit. Every card opens with its frequency as a title. Both cards are built in
 * JS template literals, so the guard reads the sources. window.Laravel.translations has no
 * fallback, so each key must exist in every locale.
 */
it('puts the every-two-weeks card in the first group on both step 3 screens', function (string $file) {
    $source = file_get_contents(base_path("resources/js/{$file}"));

    expect($source)->toContain("const shortTermPeriods = ['days', 'weeks', 'two_weeks'];")
        ->and($source)->toContain("window.Laravel.translations['plan_savings_many']")
        ->and($source)->toContain('<div class="text-lg font-semibold text-gray-900">${frequencyTitle}</div>')
        ->and($source)->not->toContain('frequencyLine');
})->with([
    'pick-date' => ['pick-date-strategy-frequency-options.js'],
    'enter-amount' => ['enter-saving-amount-strategy.js'],
]);

it('renders the every-two-weeks card on Enter saving amount, with its single-saving word', function () {
    $script = file_get_contents(base_path('resources/js/enter-saving-amount-strategy.js'));
    $view = file_get_contents(base_path('resources/views/create-piggy-bank/enter-saving-amount/step-3.blade.php'));

    expect($script)->toContain("['days', 'weeks', 'two_weeks', 'months', 'years'].forEach(frequency => {")
        ->and($view)->toContain("two_weeks: @json(__('plan_savings_one'))");
});

it('carries the every-two-weeks card strings in every locale', function (string $locale, string $frequency, string $many, string $one) {
    $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

    expect($strings['two_weeks'])->toBe($frequency)
        ->and($strings['plan_savings_many'])->toBe($many)
        ->and($strings['plan_savings_one'])->toBe($one);
})->with([
    'en' => ['en', 'every 2 weeks', 'savings', 'saving'],
    'tr' => ['tr', '2 haftada bir', 'birikim', 'birikim'],
    'fr' => ['fr', 'toutes les 2 semaines', 'versements', 'versement'],
]);

/**
 * The Enter saving amount intro lists the frequencies, and its key is the English sentence,
 * so adding every 2 weeks (#1092) renamed the key in the view and in both translated files.
 */
it('lists every 2 weeks in the Enter saving amount intro in every locale', function () {
    $key = 'Please, enter the amount you want to save regularly. This can be daily, weekly, every 2 weeks, monthly, or yearly.';
    $oldKey = 'Please, enter the amount you want to save regularly. This can be daily, weekly, monthly, or yearly.';
    $view = file_get_contents(base_path('resources/views/create-piggy-bank/enter-saving-amount/step-3.blade.php'));
    $french = json_decode(file_get_contents(base_path('lang/fr.json')), true);
    $turkish = json_decode(file_get_contents(base_path('lang/tr.json')), true);

    expect($view)->toContain("__('{$key}')")
        ->and($view)->not->toContain($oldKey)
        ->and($french)->not->toHaveKey($oldKey)
        ->and($turkish)->not->toHaveKey($oldKey)
        ->and($french[$key])->toContain('chaque semaine, toutes les 2 semaines, chaque mois')
        ->and($turkish[$key])->toContain('haftalık, 2 haftada bir, aylık');
});

it('titles every step 3 card with its frequency in every locale', function (string $locale, array $titles) {
    $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

    foreach ($titles as $period => $title) {
        expect($strings["frequency_title_{$period}"])->toBe($title);
    }
})->with([
    'en' => ['en', ['days' => 'Daily', 'weeks' => 'Weekly', 'two_weeks' => 'Every 2 weeks', 'months' => 'Monthly', 'years' => 'Yearly']],
    'tr' => ['tr', ['days' => 'Günlük', 'weeks' => 'Haftalık', 'two_weeks' => '2 haftada bir', 'months' => 'Aylık', 'years' => 'Yıllık']],
    'fr' => ['fr', ['days' => 'Chaque jour', 'weeks' => 'Chaque semaine', 'two_weeks' => 'Toutes les 2 semaines', 'months' => 'Chaque mois', 'years' => 'Chaque année']],
]);

it('reads the card title by period on both step 3 screens', function () {
    expect(file_get_contents(base_path('resources/js/pick-date-strategy-frequency-options.js')))
        ->toContain('window.Laravel.translations[`frequency_title_${type}`]')
        ->and(file_get_contents(base_path('resources/js/enter-saving-amount-strategy.js')))
        ->toContain('window.Laravel.translations[`frequency_title_${frequency}`]');
});

it('stacks the Enter saving amount cards in one column, as Pick Date does', function () {
    $view = file_get_contents(base_path('resources/views/create-piggy-bank/enter-saving-amount/step-3.blade.php'));

    // Two columns left an empty cell once a group held three cards (#1092)
    expect($view)->toContain('<div id="shortTermOptions" class="grid grid-cols-1 gap-4">')
        ->and($view)->toContain('<div id="longTermOptions" class="grid grid-cols-1 gap-4">')
        ->and($view)->not->toContain('lg:grid-cols-2 gap-4');
});

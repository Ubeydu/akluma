<?php

/**
 * Guards the strings of "Change Your Plan" across the three languages (#1139). A French or
 * Turkish string that loses or renames a placeholder prints the raw ":amount" to a saver,
 * and no page test notices unless it happens to render that string in that language.
 */

/**
 * The placeholders a string uses, sorted, whatever its plural forms.
 *
 * @return array<int, string>
 */
function replanPlaceholders(string $text): array
{
    preg_match_all('/:([a-z_]+)/', $text, $matches);
    $names = array_values(array_unique($matches[1]));
    sort($names);

    return $names;
}

it('uses the same placeholders in every language', function (string $locale) {
    $english = json_decode(file_get_contents(lang_path('en.json')), true);
    $strings = json_decode(file_get_contents(lang_path("$locale.json")), true);

    $keys = array_filter(
        array_keys($english),
        fn (string $key) => str_starts_with($key, 'replan.') || str_starts_with($key, 'features.goal_change.'),
    );

    expect($keys)->not->toBeEmpty();

    foreach ($keys as $key) {
        expect($strings)->toHaveKey($key);
        expect(replanPlaceholders($strings[$key]))->toBe(replanPlaceholders($english[$key]), "Placeholders of $key in $locale");
    }
})->with(['fr', 'tr']);

it('carries the wording the language review of #1139 settled', function (string $locale, string $key, string $text) {
    $strings = json_decode(file_get_contents(lang_path("$locale.json")), true);

    expect($strings[$key])->toBe($text);
})->with([
    'French goal question' => ['fr', 'replan.confirm.title.goal', 'Passer votre objectif à :goal ?'],
    'French goal stays' => ['fr', 'replan.result.next_goal_stays', 'Votre prochain versement est de :amount le :date. Votre objectif reste de :goal.'],
    'French schedule link' => ['fr', 'replan.result.link', 'Voir votre programme d’épargne'],
    'French finish with nothing pending' => ['fr', 'replan.complete.text_none', 'En terminant, vous marquez cette tirelire comme terminée. Vos :saved y restent.'],
    'French finish' => ['fr', 'replan.complete.text', 'En terminant, vous marquez cette tirelire comme terminée. Vos :saved y restent, et le versement prévu et son rappel s’arrêtent.|En terminant, vous marquez cette tirelire comme terminée. Vos :saved y restent, et les :count versements prévus et leurs rappels s’arrêtent.'],
    'Turkish schedule link' => ['tr', 'replan.result.link', 'Birikim programını gör'],
]);

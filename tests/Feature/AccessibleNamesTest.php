<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Illuminate\Support\Facades\Blade;

use function Pest\Laravel\actingAs;

/*
 * Names for controls that show only an icon or a bare checkbox (#1134). A screen reader and
 * an AI agent that drives the browser both read a page through its accessibility tree,
 * where a control without a name cannot be told from its neighbours. Lighthouse's
 * "Agentic browsing" audit failed the menu button, the logo link, the help button and the
 * schedule's checkboxes for this.
 *
 * The expected sentences are written out here and not read through __(), so a wrong or
 * missing entry cannot pass (codebase-notes/translation-string-conventions.md).
 */

const ACCESSIBLE_NAMES = [
    'en' => [
        'nav_menu_label' => 'Menu',
        'info_tooltip_label' => 'More information',
        'schedule_checkbox_label' => 'Mark saving :number (:date) as saved',
    ],
    'tr' => [
        'nav_menu_label' => 'Menü',
        'info_tooltip_label' => 'Daha fazla bilgi',
        'schedule_checkbox_label' => ':number. birikimi (:date) kaydedildi olarak işaretle',
    ],
    'fr' => [
        'nav_menu_label' => 'Menu',
        'info_tooltip_label' => "Plus d'informations",
        'schedule_checkbox_label' => "Marquer l'épargne :number (:date) comme enregistrée",
    ],
];

it('has every accessible name in every locale', function (string $locale) {
    $translations = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

    foreach (ACCESSIBLE_NAMES[$locale] as $key => $sentence) {
        expect($translations)->toHaveKey($key)
            ->and($translations[$key])->toBe($sentence);
    }
})->with(['en', 'tr', 'fr']);

it('names the menu button on the welcome page', function (string $locale, string $name) {
    $html = $this->get("/{$locale}")->assertOk()->getContent();

    expect($html)->toContain('<button @click="open = !open" aria-label="'.$name.'"');
})->with([
    ['en', 'Menu'],
    ['tr', 'Menü'],
    ['fr', 'Menu'],
]);

it('names the menu button and the logo link for a signed-in user', function (string $locale, string $slug, string $name) {
    $html = actingAs(User::factory()->create())->get("/{$locale}/{$slug}")->assertOk()->getContent();

    preg_match('/<button @click="open = ! open"[^>]*>/s', $html, $menuButton);
    preg_match('/<a href="[^"]*\/'.$locale.'\/'.$slug.'" aria-label="([^"]*)">\s*<svg/s', $html, $logoLink);

    expect($menuButton[0])->toContain('aria-label="'.$name.'"')
        ->and($logoLink[1] ?? null)->toBe('Akluma');
})->with([
    ['en', 'piggy-banks', 'Menu'],
    ['tr', 'kumbaralarim', 'Menü'],
    ['fr', 'mes-tirelires', 'Menu'],
]);

it('names the menu button in the guest header of an app page', function () {
    $html = $this->get('/en/faq')->assertOk()->getContent();

    expect($html)->toContain('<button @click="open = !open" aria-label="Menu"');
});

it('names every saving checkbox with its number and date', function (string $locale, string $slug, string $pending, string $saved) {
    $piggyBank = PiggyBank::factory()->for(User::factory())->create(['type' => 'scheduled']);
    ScheduledSaving::factory()->for($piggyBank)->create(['saving_number' => 3, 'saving_date' => '2027-01-15']);
    ScheduledSaving::factory()->for($piggyBank)->saved()->create(['saving_number' => 4, 'saving_date' => '2027-02-15']);

    $html = actingAs($piggyBank->user)->get("/{$locale}/{$slug}/{$piggyBank->id}")->assertOk()->getContent();

    preg_match_all('/<input type="checkbox"\s+aria-label="([^"]*)"\s+class="scheduled-saving-checkbox/s', $html, $checkboxes);

    expect(array_map('html_entity_decode', $checkboxes[1]))->toEqualCanonicalizing([$pending, $saved])
        ->and(substr_count($html, 'class="scheduled-saving-checkbox'))->toBe(2);
})->with([
    ['en', 'piggy-banks', 'Mark saving 3 (15 January 2027) as saved', 'Mark saving 4 (15 February 2027) as saved'],
    ['tr', 'kumbaralarim', '3. birikimi (15 Ocak 2027) kaydedildi olarak işaretle', '4. birikimi (15 Şubat 2027) kaydedildi olarak işaretle'],
    ['fr', 'mes-tirelires', "Marquer l'épargne 3 (15 janvier 2027) comme enregistrée", "Marquer l'épargne 4 (15 février 2027) comme enregistrée"],
]);

it('names a help button "More information" unless the call site names it', function () {
    app()->setLocale('en');

    expect(Blade::render('<x-info-tooltip text="Help" />'))->toContain('aria-label="More information"')
        ->and(Blade::render('<x-info-tooltip text="Help" label="Why this date" />'))
        ->toContain('aria-label="Why this date"')
        ->not->toContain('More information');
});

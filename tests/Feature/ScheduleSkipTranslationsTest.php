<?php

use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/**
 * Copy for skipping a saving (#572) in every locale.
 *
 * Word keys (Skip, Skipped, skipped) follow Saved and Pending: no en.json entry, English
 * through key fallback. Slug keys need an entry in all three files, because a missing
 * one renders the slug itself (codebase-notes/translation-string-conventions.md).
 */
afterEach(function () {
    Carbon::setTestNow();
});

const SKIP_SLUG_KEYS = [
    'skip_dialog_title_one',
    'skip_dialog_title_many',
    'skip_choice_spread',
    'skip_choice_lower_goal',
    'skip_dialog_goal',
    'skip_dialog_new_goal',
    'skip_dialog_ends',
    'skip_dialog_completes',
    'skip_dialog_confirm',
    'skip_dialog_confirm_many',
    'skip_dialog_unchanged',
    'skip_scope_one',
    'skip_scope_all',
    'skip_scope_choose',
    'skip_scope_choose_more',
    'skip_scope_hide_list',
    'skip_scope_chosen',
    'skip_list_row',
    'skip_list_fixed',
    'skip_list_add',
    'skip_list_added',
    'skip_spread_sentence_one',
    'skip_spread_sentence_same',
    'skip_spread_sentence_two',
    'skip_spread_sentence_range',
    'skip_amounts_show_one',
    'skip_amounts_show',
    'skip_amounts_hide_one',
    'skip_amounts_hide',
    'skip_amounts_from',
    'skip_amounts_group_one',
    'skip_amounts_group_many',
    'skip_amounts_now',
    'skip_amounts_new',
    'skip_amounts_more_one',
    'skip_amounts_more_many',
    'saving_skipped',
    'saving_skipped_goal_lowered',
    'savings_skipped_many',
    'savings_skipped_goal_lowered_many',
    'skip_saving_not_available',
    'skip_saving_nothing_to_spread',
    'saving_already_skipped',
    'session_expired_reload',
    'saving_replaced',
];

/**
 * The slug keys the old dialog used and #1048 retired; none may come back by a bad merge.
 */
const SKIP_RETIRED_KEYS = [
    'skip_dialog_title',
    'skip_dialog_group_one',
    'skip_dialog_group_many',
    'skip_dialog_goal_ends',
];

const SKIP_WORD_KEYS = ['skipped', 'Skip', 'Skipped'];

it('has every skip slug key in every locale', function (string $locale) {
    $translations = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

    foreach (SKIP_SLUG_KEYS as $key) {
        expect($translations)->toHaveKey($key);
    }
})->with(['en', 'fr', 'tr']);

it('translates every skip word key in French and Turkish', function (string $locale) {
    $translations = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

    foreach (SKIP_WORD_KEYS as $key) {
        expect($translations)->toHaveKey($key)
            ->and($translations[$key])->not->toBe($key);
    }
})->with(['fr', 'tr']);

it('has no retired skip key in any locale', function (string $locale) {
    $translations = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

    foreach (SKIP_RETIRED_KEYS as $key) {
        expect($translations)->not->toHaveKey($key);
    }
})->with(['en', 'fr', 'tr']);

it('keeps the placeholders in every locale', function (string $locale) {
    $translations = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

    $placeholders = [
        'skip_dialog_title_one' => [':number'],
        'skip_dialog_title_many' => [':count'],
        'skip_dialog_confirm_many' => [':count'],
        'skip_dialog_goal' => [':goal'],
        'skip_dialog_new_goal' => [':goal'],
        'skip_dialog_ends' => [':date'],
        'skip_scope_all' => [':count'],
        'skip_scope_chosen' => [':count', ':total'],
        'skip_list_row' => [':number', ':date'],
        'skip_spread_sentence_one' => [':amount'],
        'skip_spread_sentence_same' => [':count', ':amount'],
        'skip_spread_sentence_two' => [':count', ':low', ':high'],
        'skip_spread_sentence_range' => [':count', ':low', ':high'],
        'skip_amounts_from' => [':date'],
        'skip_amounts_group_many' => [':count'],
        'skip_amounts_more_many' => [':count'],
        'saving_skipped_goal_lowered' => [':goal'],
        'savings_skipped_many' => [':count'],
        'savings_skipped_goal_lowered_many' => [':count', ':goal'],
    ];

    foreach ($placeholders as $key => $expected) {
        foreach ($expected as $placeholder) {
            expect($translations[$key])->toContain($placeholder);
        }
    }
})->with(['en', 'fr', 'tr']);

it('heads the page\'s green messages with a word that fits a skip, not only a finished goal', function (string $locale, string $heading) {
    $translations = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

    expect($translations['success'])->toBe($heading);
})->with([
    'en' => ['en', 'Success'],
    'fr' => ['fr', 'Succès'],
    'tr' => ['tr', 'Başarılı'],
]);

it('renders the Skip button and dialog in the page locale', function (string $locale, string $slug, string $button, array $labels, string $title, string $confirm) {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => $locale]);
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'selected_frequency' => 'months',
        'currency' => 'EUR',
        'starting_amount' => null,
        'final_total' => 750,
        'created_at' => '2026-07-01 12:00:00',
    ]);
    foreach (['2026-10-23', '2026-11-23', '2026-12-23'] as $offset => $date) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => 'pending',
            'amount' => '250.00',
            'archived' => false,
        ]);
    }
    Carbon::setTestNow('2026-10-23 12:00:00');

    $html = actingAs($user)->get("/{$locale}/{$slug}/{$piggyBank->id}")->assertOk()->getContent();

    preg_match('/data-skip-dialog="([^"]*)"/', $html, $match);
    $dialog = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);

    app()->setLocale($locale);

    expect($html)->toMatch('/scheduled-saving-skip-button[^>]*>\s*'.preg_quote($button, '/').'\s*</u')
        ->and(array_column($dialog['options'], 'label'))->toBe($labels)
        ->and($dialog['title'])->toBe($title)
        ->and($dialog['options'][0]['detail']['sentence'])->toBe(__('skip_spread_sentence_same', ['count' => 2, 'amount' => MoneyFormatHelper::format(125, 'EUR')]))
        ->and($dialog['confirm'])->toBe($confirm)
        ->and($html)->toContain(e(__('skip_scope_one')))
        ->and($html)->toContain(e(__('skip_amounts_now')));
})->with([
    'fr' => ['fr', 'mes-tirelires', 'Sauter', ['Le répartir sur mes versements à venir', 'Baisser mon objectif'], 'Sauter le versement n° 1 ?', 'Oui, sauter'],
    'tr' => ['tr', 'kumbaralarim', 'Atla', ['Gelecek birikimlerime dağıt', 'Hedefimi düşür'], '1. birikim atlansın mı?', 'Evet, atla'],
]);

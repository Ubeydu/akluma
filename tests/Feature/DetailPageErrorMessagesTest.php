<?php

use App\Models\PiggyBank;
use App\Models\User;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/*
 * The messages a detail page shows in the page when a request fails (#1134). They used to
 * be hard-coded English in a browser alert(), which blocks an AI agent that drives the
 * browser. Each page hands the sentences to its script through window.piggyBankTranslations.
 *
 * The expected sentences are written out here and not read through __(), so a wrong or
 * missing entry cannot pass (codebase-notes/translation-string-conventions.md).
 */

const DETAIL_PAGE_ERROR_MESSAGES = [
    'en' => [
        'saving_status_update_failed' => 'Failed to update saving status. Please try again.',
        'savings_update_failed' => 'Failed to update your savings. Please try again.',
        'selection_load_failed' => 'Failed to load your selection. Please try again.',
        'skip_failed' => 'Failed to skip. Please try again.',
        'savings_mark_saved_failed' => 'Failed to mark your savings as saved. Please try again.',
        'piggy_bank_status_update_failed' => 'Failed to update piggy bank status. Please try again.',
    ],
    'tr' => [
        'saving_status_update_failed' => 'Birikimin durumu güncellenemedi. Lütfen tekrar dene.',
        'savings_update_failed' => 'Birikimlerin güncellenemedi. Lütfen tekrar dene.',
        'selection_load_failed' => 'Seçimin yüklenemedi. Lütfen tekrar dene.',
        'skip_failed' => 'Birikim atlanamadı. Lütfen tekrar dene.',
        'savings_mark_saved_failed' => 'Birikimlerin kaydedilemedi. Lütfen tekrar dene.',
        'piggy_bank_status_update_failed' => 'Kumbaranın durumu güncellenemedi. Lütfen tekrar dene.',
    ],
    'fr' => [
        'saving_status_update_failed' => "L'état de l'épargne n'a pas pu être mis à jour. Veuillez réessayer.",
        'savings_update_failed' => "Vos versements n'ont pas pu être mis à jour. Veuillez réessayer.",
        'selection_load_failed' => "Votre sélection n'a pas pu être chargée. Veuillez réessayer.",
        'skip_failed' => "Le versement n'a pas pu être sauté. Veuillez réessayer.",
        'savings_mark_saved_failed' => "Vos épargnes n'ont pas pu être marquées comme enregistrées. Veuillez réessayer.",
        'piggy_bank_status_update_failed' => "L'état de la tirelire n'a pas pu être mis à jour. Veuillez réessayer.",
    ],
];

function errorMessagesPage(PiggyBank $piggyBank, string $locale): TestResponse
{
    $slug = ['en' => 'piggy-banks', 'tr' => 'kumbaralarim', 'fr' => 'mes-tirelires'][$locale];

    return actingAs($piggyBank->user)->get("/{$locale}/{$slug}/{$piggyBank->id}")->assertOk();
}

it('has every error message in every locale', function (string $locale) {
    $translations = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

    foreach (DETAIL_PAGE_ERROR_MESSAGES[$locale] as $key => $sentence) {
        expect($translations)->toHaveKey($key)
            ->and($translations[$key])->toBe($sentence);
    }
})->with(['en', 'tr', 'fr']);

it('hands the scheduled page its error messages in the page language', function (string $locale) {
    $piggyBank = PiggyBank::factory()->for(User::factory())->create(['type' => 'scheduled']);

    $page = errorMessagesPage($piggyBank, $locale);

    foreach (DETAIL_PAGE_ERROR_MESSAGES[$locale] as $key => $sentence) {
        $page->assertSee($key.': "'.e($sentence).'"', false);
    }
})->with(['en', 'tr', 'fr']);

it('hands the classic page its status error message in the page language', function (string $locale) {
    $piggyBank = PiggyBank::factory()->classic()->for(User::factory())->create();
    $sentence = DETAIL_PAGE_ERROR_MESSAGES[$locale]['piggy_bank_status_update_failed'];

    errorMessagesPage($piggyBank, $locale)
        ->assertSee('piggy_bank_status_update_failed: "'.e($sentence).'"', false);
})->with(['en', 'tr', 'fr']);

it('never opens a browser alert from a detail page script', function (string $script) {
    expect(file_get_contents(resource_path("js/{$script}")))->not->toMatch('/\balert\s*\(/');
})->with(['scheduled-savings.js', 'classic-piggy-bank.js']);

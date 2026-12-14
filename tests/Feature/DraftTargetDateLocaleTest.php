<?php

use App\Models\PiggyBankDraft;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * calculateTargetDates stores two dates per frequency: target_date, a locale-formatted
 * display string, and target_date_raw, an unambiguous Y-m-d. Everything that parses one
 * back must read the raw value. Carbon::parse throws on the French form (13/11/2026) and
 * silently swaps day and month on the ambiguous ones (05/11/2026 reads as 11 May).
 */
function draftWithTargetDates(User $user): PiggyBankDraft
{
    return PiggyBankDraft::create([
        'user_id' => $user->id,
        'email' => $user->email,
        'name' => 'test',
        'currency' => 'EUR',
        'strategy' => 'enter-saving-amount',
        'frequency' => 'months',
        'price' => 400.0,
        'preview_image' => 'images/piggy_banks/default_piggy_bank.png',
        // Mirrors the shape PiggyBankDraft::serializeSessionData actually writes.
        'step1_data' => [
            'link' => null,
            'name' => 'test',
            'price' => ['amount' => 400, 'currency' => 'EUR'],
            'details' => null,
            'preview' => ['url' => null, 'image' => null, 'title' => null, 'description' => null],
            'currency' => 'EUR',
            'starting_amount' => null,
        ],
        'step3_data' => [
            'selected_frequency' => 'months',
            'saving_amount' => ['amount' => '100.00', 'currency' => 'EUR'],
            'target_dates' => [
                'months' => [
                    'periods' => 4,
                    'target_date_raw' => '2026-11-13',
                    'target_date' => '13/11/2026',
                ],
            ],
        ],
        'payment_schedule' => [
            ['payment_number' => 1, 'date' => '2026-08-13', 'amount' => ['amount' => '100.00', 'currency' => 'EUR']],
        ],
    ]);
}

it('renders the drafts list in every locale', function (string $locale, string $slug) {
    app()->setLocale($locale);
    $user = User::factory()->create();
    draftWithTargetDates($user);

    actingAs($user)->get("/{$locale}/{$slug}")->assertOk();
})->with([
    'en' => ['en', 'draft-piggy-banks'],
    'fr' => ['fr', 'tirelires-brouillons'],
    'tr' => ['tr', 'taslak-kumbaralar'],
]);

it('renders a single draft in every locale', function (string $locale, string $slug) {
    app()->setLocale($locale);
    $user = User::factory()->create();
    $draft = draftWithTargetDates($user);

    actingAs($user)->get("/{$locale}/{$slug}/{$draft->id}")->assertOk();
})->with([
    'en' => ['en', 'draft-piggy-banks'],
    'fr' => ['fr', 'tirelires-brouillons'],
    'tr' => ['tr', 'taslak-kumbaralar'],
]);

it('shows the real target date rather than a day-month swap', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    draftWithTargetDates($user);

    // 13 November, not 11 December, which is what parsing the display string would give
    // for an ambiguous value. Here the French form throws outright.
    actingAs($user)->get('/en/draft-piggy-banks')->assertSee('13 November 2026');
});

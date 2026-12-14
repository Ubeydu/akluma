<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * Guards the #533 fix for the schedule table headers.
 *
 * The first two `<th>` cells of `partials/schedule.blade.php` carried
 * `break-words max-w-[40px]`. The cap held the cell at 40px and `break-words` then broke
 * inside words to honour it, so at 360px the English "Saved in piggy bank" came down the
 * screen one or two characters per line. The cap is gone, both cells are
 * `whitespace-nowrap`, and the two long labels were shortened.
 *
 * Assertions anchor on the class attribute and on a regex that skips the rest of the
 * opening tag, never on a whole tag: a dev-mode tool injects `data-source` into rendered
 * elements and does not instrument the same ones on every run
 * (dev-notes/testing-reference.md:127).
 */
it('renders both capped schedule headers uncapped and on one line', function (string $locale, string $slug, string $inPiggyBank) {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'selected_frequency' => 'months',
    ]);

    ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'saving_date' => '2026-09-17',
        'status' => 'pending',
        'amount' => 100.00,
        'archived' => false,
    ]);

    $html = actingAs($user)->get("/{$locale}/{$slug}/{$piggyBank->id}")->assertOk()->getContent();

    expect($html)->not->toContain('max-w-[40px]');
    expect($html)->toMatch('/tracking-wider whitespace-nowrap[^>]*>\s*'.preg_quote($inPiggyBank, '/').'\s*</u');
    expect($html)->toMatch('/tracking-wider whitespace-nowrap[^>]*>\s*Nr\s*</u');
})->with([
    'en' => ['en', 'piggy-banks', 'Saved'],
    'tr' => ['tr', 'kumbaralarim', 'Kumbarada'],
    'fr' => ['fr', 'mes-tirelires', 'Épargné'],
]);

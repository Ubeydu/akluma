<?php

use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * Guards the #533 fix for the status badge on the piggy banks index.
 *
 * The title column carried `flex-1 w-[calc(100%-5rem)]`. `flex-1` is `flex: 1 1 0%`, so
 * the width declaration never applied on the main axis, but the column kept
 * `min-width: auto`, and because the h3 carries `truncate` its automatic minimum was the
 * whole untruncated name. A long name therefore claimed more than the row had and pushed
 * the badge onto its own line, while a short one left it inline. `min-w-0` on the column
 * plus `shrink-0` on the badge is the pairing
 * dev-notes/codebase-notes/tap-affordance-and-row-layout.md documents.
 *
 * The header block sits above the isClassic() split in the component, so both piggy bank
 * types render it and one fix covers both. Assertions anchor on the class attribute
 * alone, never a whole tag: a dev-mode tool injects `data-source` into rendered elements
 * and does not instrument the same ones on every run
 * (dev-notes/testing-reference.md:127).
 */
it('keeps the status badge inline beside a long piggy bank name', function (string $type) {
    app()->setLocale('en');
    $user = User::factory()->create();

    PiggyBank::factory()->create([
        'user_id' => $user->id,
        'type' => $type,
        'status' => 'active',
        'name' => 'ZSA Voyager keyboard and Navigator trackball bundle',
    ]);

    $html = actingAs($user)->get('/en/piggy-banks')->assertOk()->getContent();

    expect($html)->toContain('class="flex-1 min-w-0"');
    expect($html)->toContain('class="ml-2 shrink-0"');
    expect($html)->not->toContain('w-[calc(100%-5rem)]');
})->with(['classic', 'scheduled']);

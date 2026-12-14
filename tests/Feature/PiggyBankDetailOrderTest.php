<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * Guards the piggy bank detail section order set by #503.
 *
 * Both assertions anchor on literal English strings rather than translation keys.
 * Issue #483 records that comparing a rendered string against the same key proves
 * only that the view called the right key.
 *
 * 'Total Money Saved' is deliberately absent from the classic anchors: it renders
 * twice now, once inside the money card and once in the financial summary, so it
 * cannot prove the summary sits below the card. 'Recent activity' renders only in
 * the summary partial, which is why the fixture creates a transaction. The card's
 * heading was the classic anchor until #683 removed it; 'Amount to add' renders once,
 * inside the card's amount label.
 *
 * 'Saving Schedule' is deliberately absent from the scheduled anchors: it has no
 * entry in lang/en.json, so it renders as a raw key, and it was a substring of
 * 'Recalculate Saving Schedule', the title "Change Your Plan" replaced (#573). An
 * assertion anchored on it passed against the unmoved template. Since #865 the money card comes first on the scheduled page: its
 * 'Any amount works' line renders once, at the card's end, and 'Last Modified' is a column
 * header of the schedule table below it.
 */
it('renders the classic money card above the financial summary', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create([
        'name' => 'Classic Order Anchor',
    ]);

    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $user->id,
        'type' => 'manual_add',
        'amount' => 50.00,
    ]);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSeeInOrder([
            'Classic Order Anchor',
            'Amount to add',
            'Recent activity',
        ]);
});

it('renders the scheduled money card above the schedule and the collapsible forms', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'selected_frequency' => 'months',
        'name' => 'Scheduled Order Anchor',
    ]);

    ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'saving_date' => '2026-09-17',
        'status' => 'pending',
        'amount' => 100.00,
        'archived' => false,
    ]);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSeeInOrder([
            'Scheduled Order Anchor',
            'Total Money You Saved',
            'Any amount works',
            'Last Modified',
            'Change Your Plan',
        ])
        ->assertDontSee('Show Buttons');
});

it('returns the updated total in the add money response so the card can refresh in place', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD']);

    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $user->id,
        'type' => 'manual_add',
        'amount' => 50.00,
    ]);

    $this->actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/{$piggyBank->id}/add-remove-money", [
            'type' => 'manual_add',
            'amount' => '25.00',
        ])
        ->assertSuccessful()
        ->assertJsonPath('new_total', '$75.00');
});

/**
 * #503 moved the manual money form to the top of the scheduled page, so it must render
 * inert from the first byte rather than flashing enabled until scheduled-savings.js runs.
 * Before this change the section had no server-side status gate at all.
 */
it('renders the scheduled manual money section inert for a non-active piggy bank', function (string $status) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => $status,
        'selected_frequency' => 'months',
    ]);

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->getContent();

    // Only the form's wrapper is faded and locked; the figures and the bar above it are not (#584)
    expect($html)->toMatch('/id="manual-money-lock" class="opacity-50 pointer-events-none"/');
    expect($html)->not->toMatch('/id="manual-money-section" class="[^"]*(opacity-50|pointer-events-none)/');
    expect($html)->toMatch('/id="manual-amount"[^>]*\sdisabled/');

    $lock = strpos($html, 'id="manual-money-lock"');
    $sectionEnd = strpos($html, '</section>', $lock);
    expect(strpos($html, 'id="money-card-total"'))->toBeLessThan($lock)
        ->and(strpos($html, 'id="money-card-remaining"'))->toBeLessThan($lock)
        ->and(strpos($html, 'id="money-card-progress-fill"'))->toBeLessThan($lock)
        ->and(strpos($html, 'id="money-card-progress-text"'))->toBeLessThan($lock)
        ->and(strpos($html, 'id="manual-money-form"'))->toBeGreaterThan($lock)->toBeLessThan($sectionEnd);
})->with(['done', 'paused', 'cancelled']);

it('leaves the scheduled manual money section enabled for an active piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'selected_frequency' => 'months',
    ]);

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->getContent();

    expect($html)->toContain('id="manual-money-lock" class=""');
    expect($html)->not->toMatch('/id="manual-money-section" class="[^"]*pointer-events-none/');
    expect($html)->not->toMatch('/id="manual-amount"[^>]*\sdisabled/');
});

it('fades only the form on a closed classic piggy bank, not the figures or the bar (#584)', function (string $status) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->withTarget(100.00)->create(['currency' => 'USD', 'status' => $status]);

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->getContent();

    expect($html)->toMatch('/id="money-lock" class="opacity-50 pointer-events-none"/');
    expect($html)->not->toMatch('/id="money-section" class="[^"]*(opacity-50|pointer-events-none)/');
    expect($html)->toMatch('/id="money-amount"[^>]*\sdisabled/');

    $lock = strpos($html, 'id="money-lock"');
    expect(strpos($html, 'id="money-total"'))->toBeLessThan($lock)
        ->and(strpos($html, 'id="money-target-slot"'))->toBeLessThan($lock)
        ->and(strpos($html, 'id="money-progress-fill"'))->toBeLessThan($lock)
        ->and(strpos($html, 'id="money-progress-text"'))->toBeLessThan($lock)
        ->and(strpos($html, 'id="money-form"'))->toBeGreaterThan($lock);
})->with(['done', 'cancelled']);

it('leaves the classic money form enabled for an active piggy bank (#584)', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->withTarget(100.00)->create(['currency' => 'USD']);

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->getContent();

    expect($html)->toContain('id="money-lock" class=""');
    expect($html)->not->toMatch('/id="money-section" class="[^"]*(opacity-50|pointer-events-none)/');
    expect($html)->not->toMatch('/id="money-amount"[^>]*\sdisabled/');
});

/**
 * The financial summary's key is its own English sentence, so a Blade edit that misses
 * lang/*.json fails invisibly in English and renders English text to French and Turkish
 * readers. This reads the key out of the view rather than restating it.
 */
it('resolves every forecast copy key in every locale', function (string $locale) {
    $blade = file_get_contents(resource_path('views/partials/schedule-forecast.blade.php'));

    preg_match_all("/__\('(forecast_[a-z_]+)'/", $blade, $matches);
    $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

    expect($matches[1])->not->toBeEmpty();
    foreach (array_unique($matches[1]) as $key) {
        expect($strings)->toHaveKey($key);
    }
})->with(['en', 'tr', 'fr']);

it('no longer tells saving reminder readers to scroll to the end of the page', function (string $locale, string $stalePhrase) {
    $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

    expect($strings['saving_reminder_additional_message'])->not->toContain($stalePhrase);
})->with([
    ['en', 'near the end'],
    ['tr', 'alt tarafında'],
    ['fr', 'vers la fin'],
    // #865: the card has no section title to name, so the email points at the top of the page
    ['en', ':section'],
    ['tr', ':section'],
    ['fr', ':section'],
]);

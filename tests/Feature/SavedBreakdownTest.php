<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * The breakdown under Total Money You Saved on the scheduled detail page (#646). It replaces
 * the old "Money you added or took out" line, which showed only the hand-moved part next to
 * a total that counts everything. The three parts are read from the same ledger rows as the
 * balance, so they always add up to it. Assertions read the block by its id and match literal
 * text, because a dev-mode tool injects data-source into rendered tags (testing-reference.md).
 */

/**
 * @param  array<int, array{0: string, 1: float}>  $rows  Ledger rows as [type, signed amount]
 */
function breakdownBank(User $user, array $rows, string $currency = 'EUR'): PiggyBank
{
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'selected_frequency' => 'days',
        'currency' => $currency,
        'name' => 'Breakdown Bank',
    ]);

    ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'saving_date' => '2026-10-01',
        'status' => 'pending',
        'amount' => 100.00,
        'archived' => false,
    ]);

    foreach ($rows as [$type, $amount]) {
        $piggyBank->transactions()->create(['user_id' => $user->id, 'type' => $type, 'amount' => $amount]);
    }

    return $piggyBank;
}

/**
 * The breakdown list as plain text, tags stripped and spaces collapsed: "Starting Amount €200.00 From ...".
 */
function breakdownBlock(string $html): string
{
    $start = strpos($html, 'id="saved-breakdown"');

    if ($start === false) {
        return '';
    }

    $block = substr($html, $start, strpos($html, '</ul>', $start) - $start);

    return trim(preg_replace('/\s+/', ' ', strip_tags('<ul '.$block)));
}

it('splits the total into its three parts and they add up', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = breakdownBank($user, [
        ['starting_amount', 200.00],
        ['scheduled_add', 100.00],
        ['scheduled_add', 100.00],
        ['scheduled_add', 100.00],
        ['manual_add', 100.00],
    ]);

    expect($piggyBank->savedBreakdown())->toBe(['starting' => 200.0, 'plan' => 300.0, 'manual' => 100.0])
        ->and($piggyBank->balance)->toBe(600.0);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();
    $block = breakdownBlock($html);

    expect($block)->toContain('Starting Amount €200.00')
        ->and($block)->toContain('From your saving plan €300.00')
        ->and($block)->toContain('Added or taken out by you + €100.00');
});

it('nets an untick against its tick, whatever amount was ticked', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    // Tick 100, tick a custom 60, tick 100, then untick the 60: the untick reverses what was ticked
    $piggyBank = breakdownBank($user, [
        ['starting_amount', 200.00],
        ['scheduled_add', 100.00],
        ['scheduled_add', 60.00],
        ['scheduled_add', 100.00],
        ['scheduled_add', -60.00],
    ]);

    $block = breakdownBlock(actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->getContent());

    expect($piggyBank->balance)->toBe(400.0)
        ->and($block)->toContain('Starting Amount €200.00')
        ->and($block)->toContain('From your saving plan €200.00');
});

it('shows a negative hand-moved part with its sign', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = breakdownBank($user, [
        ['starting_amount', 200.00],
        ['scheduled_add', 300.00],
        ['manual_add', 100.00],
        ['manual_withdraw', -150.00],
    ]);

    $block = breakdownBlock(actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->getContent());

    expect($piggyBank->savedBreakdown()['manual'])->toBe(-50.0)
        ->and($block)->toContain('Added or taken out by you -€50.00');
});

it('leaves parts that are zero out', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = breakdownBank($user, [
        ['scheduled_add', 200.00],
        ['manual_add', 50.00],
    ]);

    $block = breakdownBlock(actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->getContent());

    expect($block)->toContain('From your saving plan €200.00')
        ->and($block)->toContain('Added or taken out by you + €50.00')
        ->and($block)->not->toContain('Starting Amount');
});

it('shows no breakdown when only one part has money', function (array $rows) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = breakdownBank($user, $rows);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

    expect($html)->not->toContain('id="saved-breakdown"');
})->with([
    'plan only' => [[['scheduled_add', 100.00], ['scheduled_add', 100.00]]],
    'starting amount only' => [[['starting_amount', 200.00]]],
    'hand-moved only' => [[['manual_add', 100.00]]],
    'nothing yet' => [[]],
    'a plan that was ticked and unticked back to nothing' => [[['scheduled_add', 100.00], ['scheduled_add', -100.00]]],
]);

it('keeps the parts equal to the balance whatever the ledger holds', function (array $rows) {
    $user = User::factory()->create();
    $piggyBank = breakdownBank($user, $rows);

    $parts = $piggyBank->savedBreakdown();

    expect(round($parts['starting'] + $parts['plan'] + $parts['manual'], 2))->toBe(round($piggyBank->balance, 2));
})->with([
    'every type' => [[['starting_amount', 200.00], ['scheduled_add', 99.99], ['manual_add', 0.01], ['manual_withdraw', -30.50]]],
    'more taken out than added' => [[['manual_add', 10.00], ['manual_withdraw', -25.00]]],
    'a balance below zero' => [[['scheduled_add', 100.00], ['scheduled_add', -130.00]]],
]);

it('removes the old hand-moved line from both detail pages', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $scheduled = breakdownBank($user, [['scheduled_add', 200.00], ['manual_add', 50.00]]);
    $classic = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'EUR']);
    $classic->transactions()->create(['user_id' => $user->id, 'type' => 'manual_add', 'amount' => 70.00]);

    foreach ([$scheduled, $classic] as $piggyBank) {
        actingAs($user)->get("/en/piggy-banks/$piggyBank->id")
            ->assertOk()
            ->assertDontSee('Money you added or took out')
            ->assertDontSee('(added)');
    }
});

it('shows no breakdown on a classic piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $classic = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'EUR']);
    $classic->transactions()->create(['user_id' => $user->id, 'type' => 'manual_add', 'amount' => 70.00]);

    actingAs($user)->get("/en/piggy-banks/$classic->id")
        ->assertOk()
        ->assertDontSee('id="saved-breakdown"', false);
});

it('refreshes the breakdown with the financial summary after a money move', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = breakdownBank($user, [['starting_amount', 200.00], ['scheduled_add', 100.00]]);

    $piggyBank->transactions()->create(['user_id' => $user->id, 'type' => 'manual_add', 'amount' => 10.00]);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id/financial-summary")->assertOk()->getContent();

    expect(breakdownBlock($html))->toContain('Added or taken out by you + €10.00');
});

it('names the parts in each locale', function (string $locale, string $starting, string $plan, string $manual) {
    app()->setLocale($locale);
    $user = User::factory()->create(['language' => $locale]);
    $piggyBank = breakdownBank($user, [
        ['starting_amount', 200.00],
        ['scheduled_add', 100.00],
        ['manual_add', 50.00],
    ]);

    $block = breakdownBlock(actingAs($user)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))->getContent());

    expect($block)->toContain($starting)
        ->and($block)->toContain($plan)
        ->and($block)->toContain($manual);
})->with([
    'fr' => ['fr', 'Montant de départ', 'Via le plan d’épargne', 'Ajouté ou retiré à la main'],
    'tr' => ['tr', 'Önden kumbarana koyduğun para', 'Birikim planından', 'Kendin eklediğin veya çıkardığın para'],
]);

it('no longer carries the keys of the old line', function (string $locale) {
    $strings = json_decode(file_get_contents(lang_path("$locale.json")), true);

    expect($strings)->not->toHaveKeys(['Money you added or took out', 'added', 'took out'])
        ->and($strings)->toHaveKeys(['saved_breakdown_plan', 'saved_breakdown_manual']);
})->with(['en', 'fr', 'tr']);

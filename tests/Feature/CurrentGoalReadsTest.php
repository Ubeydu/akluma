<?php

use App\Models\PiggyBank;
use App\Models\User;
use App\Models\Vault;

use function Pest\Laravel\actingAs;

/**
 * Guards the #470 rule that every screen showing or dividing by "the goal" reads
 * PiggyBank::current_goal, never final_total alone.
 *
 * A recalculation that enlarges the goal stores the new figure in uptodate_final_total and
 * leaves final_total at the creation value. Four reads used final_total alone, so after a
 * recalculation from 1000 to 1300 with 600 saved the card bar showed 30% instead of 46%,
 * the vault page printed the old goal, and a done piggy bank holding exactly 1300 was told
 * it had saved more than its goal.
 *
 * Assertions anchor on substrings, never a whole tag (dev-notes/testing-reference.md:127).
 */
function recalculatedPiggyBank(User $user, float $saved, array $attributes = []): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create(array_merge([
        'user_id' => $user->id,
        'status' => 'active',
        'currency' => 'TRY',
        'starting_amount' => 0,
        'final_total' => 1000,
        'uptodate_final_total' => 1300,
    ], $attributes));

    $piggyBank->transactions()->create([
        'user_id' => $user->id,
        'type' => 'scheduled_add',
        'amount' => $saved,
    ]);

    return $piggyBank;
}

it('sizes the card progress bar against the current goal', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    recalculatedPiggyBank($user, 600);

    $html = actingAs($user)->get('/en/piggy-banks')->assertOk()->getContent();

    expect($html)->toContain('width: 46%');
    expect($html)->not->toContain('width: 30%');
});

it('prints the current goal on the vault page', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $vault = Vault::factory()->for($user)->create();
    recalculatedPiggyBank($user, 600, ['vault_id' => $vault->id]);

    actingAs($user)->get('/en/vaults/'.$vault->id)
        ->assertOk()
        ->assertSee('1,300.00 TRY')
        ->assertDontSee('1,000.00 TRY');
});

it('shows a finished card one goal row, the updated goal', function (string $status) {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    recalculatedPiggyBank($user, 1100, ['status' => $status]);

    actingAs($user)->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('Updated Goal')
        ->assertSee('1,300.00')
        ->assertDontSee('Original Goal')
        ->assertDontSee('Current Projected')
        ->assertDontSee('1,000.00');
})->with(['done', 'cancelled']);

it('keeps the original goal row on a finished card that was never recalculated', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    recalculatedPiggyBank($user, 1000, ['status' => 'done', 'uptodate_final_total' => null]);

    actingAs($user)->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('Original Goal')
        ->assertDontSee('Updated Goal');
});

it('keeps both goal rows on a card that is still running', function (string $status) {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    recalculatedPiggyBank($user, 600, ['status' => $status]);

    actingAs($user)->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('Original Goal')
        ->assertSee('Current Projected')
        ->assertDontSee('Updated Goal');
})->with(['active', 'paused']);

it('judges a done piggy bank against the current goal', function (float $saved, string $expected, string $url) {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $piggyBank = recalculatedPiggyBank($user, $saved, ['status' => 'done']);

    $messages = [
        'You saved more than your goal!',
        'You saved less than your goal.',
        'You reached your goal!',
    ];

    $response = actingAs($user)->get(str_replace('{id}', (string) $piggyBank->id, $url))->assertOk();

    $response->assertSee($expected);
    foreach (array_diff($messages, [$expected]) as $other) {
        $response->assertDontSee($other);
    }
})->with([
    'card, exactly the goal' => [1300.0, 'You reached your goal!', '/en/piggy-banks'],
    'card, below the enlarged goal' => [1100.0, 'You saved less than your goal.', '/en/piggy-banks'],
    'detail page, exactly the goal' => [1300.0, 'You reached your goal!', '/en/piggy-banks/{id}'],
    'detail page, below the enlarged goal' => [1100.0, 'You saved less than your goal.', '/en/piggy-banks/{id}'],
]);

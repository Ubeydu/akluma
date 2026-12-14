<?php

use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * The schedule summary shows three count badges. "Pending" had no French or Turkish
 * entry, so the badge fell back to the English key beside two translated neighbours.
 */
it('translates the pending badge on the saving schedule', function (string $locale, string $expected) {
    $user = User::factory()->create(['language' => $locale]);
    $piggyBank = PiggyBank::factory()->for($user)->create(['type' => 'scheduled', 'status' => 'active']);
    $slug = config("route-slugs.routes.piggy-banks.{$locale}");

    actingAs($user)
        ->get("/{$locale}/{$slug}/{$piggyBank->id}")
        ->assertOk()
        ->assertSee($expected.':')
        ->assertDontSee('Pending:');
})->with([
    ['fr', 'En attente'],
    ['tr', 'Bekleyen'],
]);

<?php

use App\Models\PiggyBank;
use App\Models\User;
use Illuminate\Support\Js;

use function Pest\Laravel\actingAs;

/**
 * The classic detail page builds its submit label inside an Alpine x-text expression.
 * The French strings ("Ajouter de l'argent", "Retirer de l'argent") contain an apostrophe,
 * which used to terminate the hand-quoted JavaScript string and left the button empty.
 * The labels must be emitted through the JavaScript encoder, never quoted by hand.
 */
it('emits the classic submit labels as escaped JavaScript strings', function (string $locale) {
    $user = User::factory()->create(['language' => $locale]);
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create();
    $slug = config("route-slugs.routes.piggy-banks.{$locale}");

    $response = actingAs($user)
        ->get("/{$locale}/{$slug}/{$piggyBank->id}")
        ->assertOk();

    app()->setLocale($locale);

    $response
        ->assertSee(Js::from(__('classic_add_money_button'))->toHtml(), false)
        ->assertSee(Js::from(__('classic_withdraw_button'))->toHtml(), false);
})->with(['en', 'fr', 'tr']);

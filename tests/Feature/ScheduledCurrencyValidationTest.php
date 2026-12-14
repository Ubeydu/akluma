<?php

use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * The scheduled create flow validates the currency against CurrencyHelper::codes(),
 * like the classic flow and the income form already did. Until #76 it accepted any
 * three-letter string, so a crafted request could store a currency no dropdown offers.
 */
it('rejects a currency that is not in the configured list on step 2', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->from('/en/create-piggy-bank/step-1')
        ->post('/en/create-piggy-bank/step-2', [
            'name' => 'Trip',
            'price_whole' => '1000',
            'price_cents' => '00',
            'currency' => 'ABC',
        ])
        ->assertRedirect('/en/create-piggy-bank/step-1')
        ->assertSessionHasErrors('currency');
});

it('accepts a configured currency on step 2', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/step-2', [
            'name' => 'Trip',
            'price_whole' => '1000',
            'price_cents' => '00',
            'currency' => 'EUR',
        ])
        ->assertOk()
        ->assertSessionHasNoErrors();
});

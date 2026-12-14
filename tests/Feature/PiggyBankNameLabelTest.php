<?php

use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * The field labelled "Product Name" holds piggy_banks.name, which users fill with goals
 * that are not products at all. step1_name_placeholder already offers "school fee" and
 * "capital for launching business" as examples, and the classic creation form already
 * calls it "Name your piggy bank". This guards the renamed label against a regression.
 */
it('labels the name field as the piggy bank name, not a product name', function (string $factoryState) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = $factoryState === 'classic'
        ? PiggyBank::factory()->for($user)->classic()->create()
        : PiggyBank::factory()->for($user)->create(['type' => 'scheduled', 'status' => 'active']);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('Piggy Bank Name')
        ->assertDontSee('Product Name');
})->with(['classic', 'scheduled']);

it('translates the piggy bank name label away from the purchase wording', function (string $locale, string $expected) {
    $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

    expect($strings)->toHaveKey('Piggy Bank Name');
    expect($strings['Piggy Bank Name'])->toBe($expected);
    expect($strings)->not->toHaveKey('Product Name');
})->with([
    ['fr', 'Nom de la tirelire'],
    ['tr', 'Kumbara adı'],
]);

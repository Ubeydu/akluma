<?php

use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * Guards the #534 removal of the buy-a-product framing from the piggy bank labels.
 *
 * Akluma was built assuming a piggy bank exists to buy a thing, and the copy said so:
 * "Price of the item you want to buy", "Product Details", "Product Link". Three of the
 * keys had no en.json entry at all, so the key text was the English UI and the only fix
 * was to rename the key and every call site together, the #503 Product Name recipe.
 *
 * Every assertion here is against literal text, never assertSee(__('key')), for the
 * reason dev-notes/codebase-notes/translation-string-conventions.md records: comparing
 * the page against the same key proves the view called the key, not that the key says
 * what was intended.
 */
it('carries the neutral display keys in every non-English locale and drops the purchase keys everywhere', function (string $locale, ?string $goalAmount, ?string $link, string $linkLabel) {
    $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

    if ($goalAmount === null) {
        expect($strings)->not->toHaveKey('Saving Goal Amount');
        expect($strings)->not->toHaveKey('Link');
    } else {
        expect($strings['Saving Goal Amount'])->toBe($goalAmount);
        expect($strings['Link'])->toBe($link);
    }

    expect($strings['4. Link (optional field)'])->toBe($linkLabel);

    foreach ([
        'Item Price',
        'Product Price',
        'Product Details',
        'Product Link',
        '3. Product link (optional field)',
        'price',
        'purchase_date',
        '2. Price of the item (required field)',
        '1. I am saving for a (required field)',
        'Starting amount cannot be greater than or equal to the price. Please put a smaller amount.',
        'The difference between starting amount and price cannot be less than 100. Please check.',
        "Sorry. We weren't able to create a saving plan for you. Try with a different price or date.",
    ] as $deletedKey) {
        expect($strings)->not->toHaveKey($deletedKey);
    }
})->with([
    'en' => ['en', null, null, '4. Link if you are saving to buy something (optional field)'],
    'tr' => ['tr', 'Biriktirmek istediğin tutar', 'Link', '4. Bir şey almak için biriktiriyorsan, ürün linki (doldurulması zorunlu değil)'],
    'fr' => ['fr', 'Montant à économiser', 'Lien', '4. Lien du produit si vous économisez pour acheter quelque chose (champ facultatif)'],
]);

/**
 * These three strings were already neutral in English and still described buying a
 * product in Turkish or French, so checking the pages in English reported the app as
 * clean. The values are pinned by their purchase vocabulary being absent rather than by
 * their full text, so a later rewording does not have to touch this test.
 */
it('describes a saving goal rather than a purchase in the Turkish and French strategy and validation copy', function (string $locale, array $purchaseWords) {
    $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

    $copy = implode(' ', [
        $strings['pick_date_strategy_definition'],
        $strings['enter_saving_amount_strategy_definition'],
        $strings['Starting amount cannot be greater than or equal to your saving goal. Please put a smaller amount.'],
        $strings['The difference between starting amount and your saving goal cannot be less than 100. Please check.'],
    ]);

    foreach ($purchaseWords as $word) {
        expect($copy)->not->toContain($word);
    }
})->with([
    'tr' => ['tr', ['ürünü al', 'almak istediğin şeyin', 'fiyat']],
    'fr' => ['fr', ['objectif d’achat', 'objectif d\'achat', 'prix']],
]);

it('names the amount field as the saving goal in validation messages', function (string $locale, string $expected) {
    app()->setLocale($locale);

    expect(__('validation.attributes.price_whole'))->toBe($expected);
})->with([
    ['en', 'saving goal amount'],
    ['tr', 'Birikim tutarı'],
    ['fr', 'montant à économiser'],
]);

/**
 * Both detail pages render in English through the key fallback, so the removed keys
 * would reappear verbatim there. The French render is the one that catches the other
 * failure, a renamed key whose fr entry was forgotten and silently shows English.
 */
it('renders the detail pages without the purchase labels', function (string $factoryState) {
    $user = User::factory()->create();
    $piggyBank = $factoryState === 'classic'
        ? PiggyBank::factory()->for($user)->classic()->create()
        : PiggyBank::factory()->for($user)->create(['type' => 'scheduled', 'status' => 'active']);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('Link')
        ->assertDontSee('Product Link')
        ->assertDontSee('Product Price')
        ->assertDontSee('Item Price')
        ->assertDontSee('Product Details');

    actingAs($user)
        ->get("/fr/mes-tirelires/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('Lien')
        ->assertDontSee('Lien du produit')
        ->assertDontSee('Product Link');
})->with(['classic', 'scheduled']);

it('shows the first entered amount on the scheduled detail page in French', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create(['type' => 'scheduled', 'status' => 'active']);

    actingAs($user)
        ->get("/fr/mes-tirelires/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('Montant saisi au départ')
        ->assertDontSee('detail_first_entered_amount')
        ->assertDontSee("Prix de l'article");
});

/**
 * pick-date/step-3.blade.php bridges translations to JavaScript by dumping one locale's
 * JSON into window.Laravel.translations, with no key fallback. A key read that way and
 * missing from en.json renders the literal word "undefined", which is what the English
 * no-saving-plan panel did until #534. The key is read out of the JS source so the two
 * cannot drift, and en.json is asserted along with tr and fr because this is the one
 * place the leave-en.json-empty convention does not apply.
 */
it('has an entry in every locale for the key the no-saving-plan panel reads from JavaScript', function () {
    $source = file_get_contents(base_path('resources/js/pick-date-strategy-frequency-options.js'));

    preg_match("/translations\['(Sorry\. We weren\\\\'t able to create a saving plan[^\]]*)'\]/", $source, $matches);
    expect($matches)->toHaveCount(2);

    $key = str_replace("\\'", "'", $matches[1]);
    expect($key)->toBe("Sorry. We weren't able to create a saving plan for you. Try with a different amount or date.");

    foreach (['en', 'tr', 'fr'] as $locale) {
        $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);
        expect($strings)->toHaveKey($key);
        expect($strings[$key])->not->toBeEmpty();
    }
});

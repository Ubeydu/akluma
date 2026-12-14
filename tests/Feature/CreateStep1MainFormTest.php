<?php

use App\Models\User;
use Dom\HTMLDocument;

use function Pest\Laravel\actingAs;

/**
 * resources/js/create-piggy.js finds the step 1 form by id="mainForm" and attaches the
 * Next button's re-check to its required fields (#818). A signed-in saver's page carries
 * the navigation's logout form before it, so the id is the only reliable hook, and the
 * page must keep rendering it with the required name and amount fields inside.
 */
it('renders the step 1 form with the id the script looks up', function (bool $signedIn) {
    $response = $signedIn
        ? actingAs(User::factory()->create())->get('/en/create-piggy-bank/step-1')
        : $this->get('/en/create-piggy-bank/step-1');

    $document = HTMLDocument::createFromString($response->assertOk()->getContent(), LIBXML_NOERROR);

    expect($document->querySelector('form#mainForm input#name[required]'))->not->toBeNull()
        ->and($document->querySelector('form#mainForm input#price_whole[required]'))->not->toBeNull();
})->with([
    'signed in' => true,
    'guest' => false,
]);

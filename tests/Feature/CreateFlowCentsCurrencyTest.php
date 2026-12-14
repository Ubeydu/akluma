<?php

use App\Models\User;
use Brick\Money\Money;

use function Pest\Laravel\actingAs;

/**
 * The cents boxes on step 1 and enter-amount step 3 follow the same currency as the picker
 * and the server (#908). They used to read the session currency, which every new session
 * starts on USD whatever the account currency.
 */
it('reads the account currency on step 1 for a signed-in user on a fresh session', function (string $account, string $session, string $cents) {
    $user = User::factory()->create(['currency' => $account]);

    $html = actingAs($user)->withSession(['currency' => $session])
        ->get('/en/create-piggy-bank/step-1')
        ->assertOk()
        ->getContent();

    expect($html)->toMatch('/<input type="hidden" name="currency" value="'.$account.'"/')
        ->and($html)->toMatch('/id="starting_amount_currency"[^>]*value="'.$account.'"/s')
        ->and(stepOneCentsBox($html, 'price_cents'))->toBe($cents)
        ->and(stepOneCentsBox($html, 'starting_amount_cents'))->toBe($cents);
})->with([
    'JPY account, USD session' => ['JPY', 'USD', 'disabled'],
    'USD account, XOF session' => ['USD', 'XOF', 'enabled'],
]);

it('reads the stored plan currency on step 1 over the account and the session', function () {
    $user = User::factory()->create(['currency' => 'USD']);

    $html = actingAs($user)->withSession([
        'currency' => 'USD',
        'pick_date_step1' => ['currency' => 'JPY', 'price' => Money::of(10000, 'JPY')],
    ])->get('/en/create-piggy-bank/step-1')->assertOk()->getContent();

    expect($html)->toMatch('/<input type="hidden" name="currency" value="JPY"/')
        ->and(stepOneCentsBox($html, 'price_cents'))->toBe('disabled');
});

it('reads the session currency on step 1 for a guest', function () {
    $html = $this->withSession(['currency' => 'JPY'])
        ->get('/en/create-piggy-bank/step-1')
        ->assertOk()
        ->getContent();

    expect($html)->toMatch('/<input type="hidden" name="currency" value="JPY"/')
        ->and(stepOneCentsBox($html, 'price_cents'))->toBe('disabled');
});

/**
 * A step 1 cents box is always rendered since #236, so the currency can switch in the browser,
 * and is disabled (and hidden) for a zero-decimal currency, which keeps it out of the submit.
 *
 * @return 'enabled'|'disabled'|'absent'
 */
function stepOneCentsBox(string $html, string $id): string
{
    if (! preg_match('/<input([^>]*)id="'.$id.'"/', $html, $match)) {
        return 'absent';
    }

    return str_contains($match[1], 'disabled') ? 'disabled' : 'enabled';
}

function enterAmountStep3For(string $planCurrency, string $sessionCurrency, ?User $user = null): string
{
    $test = $user ? actingAs($user) : test();

    return $test->withSession([
        'currency' => $sessionCurrency,
        'chosen_strategy' => 'enter-saving-amount',
        'pick_date_step1' => [
            'name' => 'Cents',
            'currency' => $planCurrency,
            'price' => Money::of(100000, $planCurrency),
            'starting_amount' => null,
            'preview' => [],
        ],
    ])->get('/en/create-piggy-bank/enter-saving-amount/step-3')->assertOk()->getContent();
}

it('reads the plan currency on enter-amount step 3, not the session', function (string $plan, string $session, bool $cents) {
    $html = enterAmountStep3For($plan, $session, User::factory()->create(['currency' => $session]));

    expect(str_contains($html, 'id="saving_amount_cents"'))->toBe($cents);
})->with([
    'JPY plan, USD session' => ['JPY', 'USD', false],
    'USD plan, JPY session' => ['USD', 'JPY', true],
]);

it('hides the step 3 cents box for a guest with a JPY plan', function () {
    expect(enterAmountStep3For('JPY', 'JPY'))->not->toContain('id="saving_amount_cents"');
});

/**
 * A pick on step 1 no longer switches the account or session currency (#236), so a failed
 * submit has to bring back the picked currency and the typed cents from the old input.
 */
it('comes back from a failed step 1 submit on the picked currency, not the account one', function (bool $signedIn) {
    $test = $signedIn ? actingAs(User::factory()->create(['currency' => 'USD'])) : test();

    $html = $test->withSession(['currency' => 'USD'])
        ->from('/en/create-piggy-bank/step-1')
        ->followingRedirects()
        ->post('/en/create-piggy-bank/step-2', [
            'name' => 'Camera',
            'price_whole' => '1500',
            'currency' => 'JPY',
            'link' => 'not a link',
        ])
        ->assertOk()
        ->getContent();

    expect($html)->toMatch('/<input type="hidden" name="currency" value="JPY"/')
        ->and($html)->toMatch('/id="starting_amount_currency"[^>]*value="JPY"/s')
        ->and(stepOneCentsBox($html, 'price_cents'))->toBe('disabled')
        ->and(stepOneCentsBox($html, 'starting_amount_cents'))->toBe('disabled');
})->with([
    'signed in' => [true],
    'guest' => [false],
]);

it('keeps the typed cents, padded to two digits, after a failed step 1 submit', function (string $startingWhole, string $startingCents, string $expectedStartingCents) {
    $html = actingAs(User::factory()->create(['currency' => 'USD']))
        ->from('/en/create-piggy-bank/step-1')
        ->followingRedirects()
        ->post('/en/create-piggy-bank/step-2', [
            'name' => 'Camera',
            'price_whole' => '1500',
            'price_cents' => '05',
            'starting_amount_whole' => $startingWhole,
            'starting_amount_cents' => $startingCents,
            'currency' => 'EUR',
            'link' => 'not a link',
        ])
        ->assertOk()
        ->getContent();

    expect($html)->toMatch('/<input type="hidden" name="currency" value="EUR"/')
        ->and($html)->toMatch('/id="price_cents"[^>]*value="05"/s')
        ->and($html)->toMatch('/id="starting_amount_cents"[^>]*value="'.$expectedStartingCents.'"/s');
})->with([
    'starting amount with cents' => ['200', '07', '07'],
    'no starting amount' => ['', '', ''],
]);

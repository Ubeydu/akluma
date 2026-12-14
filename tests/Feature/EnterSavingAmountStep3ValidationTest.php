<?php

use App\Models\User;
use Brick\Money\Money;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * Guards the amount rule on the enter-saving-amount step 3 submit (#470).
 *
 * The step validated saving_amount as numeric|min:0.01 for every currency and then handed
 * it to Money::of(), which refuses to round. A fractional XOF amount, or a third decimal in
 * any currency, therefore threw RoundingNecessaryException and returned a 500. The page
 * renders no cents box for a zero-decimal currency, so it took a hand-built request, but
 * the guarantee belongs in validation.
 *
 * The form submits whole + '.' + cents, so a legitimate XOF amount arrives as "5000.00".
 * A rule that demanded a bare integer would reject every real XOF user; the first two
 * datasets pin that.
 */
function postEnterSavingAmountStep3(string $currency, string $amount): TestResponse
{
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    return actingAs($user)
        ->withSession([
            'chosen_strategy' => 'enter-saving-amount',
            'pick_date_step1' => [
                'name' => 'Step 3 rule',
                'currency' => $currency,
                'price' => Money::of(100000, $currency),
                'starting_amount' => Money::of(0, $currency),
                'preview' => [],
            ],
        ])
        ->from('/en/create-piggy-bank/enter-saving-amount/step-3')
        ->post('/en/create-piggy-bank/enter-saving-amount/process-step-3', [
            'selected_frequency' => 'months',
            'saving_amount' => $amount,
            'target_dates' => '{}',
        ]);
}

it('accepts an amount the currency can hold', function (string $currency, string $amount) {
    postEnterSavingAmountStep3($currency, $amount)
        ->assertSessionHasNoErrors()
        ->assertRedirect('/en/create-piggy-bank/enter-saving-amount/show-summary');
})->with([
    'XOF as the form sends it' => ['XOF', '5000.00'],
    'XOF bare integer' => ['XOF', '5000'],
    'EUR with cents' => ['EUR', '100.50'],
    'EUR single decimal' => ['EUR', '100.5'],
    'JPY as the form sends it' => ['JPY', '5000.00'],
    'KWD with cents' => ['KWD', '100.50'],
]);

it('shows the refusal on the step 3 page rather than reloading it silently', function () {
    // The rule rejects the hidden saving_amount field, and the page used to render errors
    // only for the two visible inputs, so the message sat in the session unseen.
    $response = postEnterSavingAmountStep3('XOF', '10.5');

    $message = session('errors')->first('saving_amount');
    expect($message)->not->toBeEmpty();

    $this->get($response->headers->get('Location'))
        ->assertOk()
        ->assertSee($message);
});

it('refuses an amount the currency cannot hold, as a validation error', function (string $currency, string $amount) {
    postEnterSavingAmountStep3($currency, $amount)
        ->assertRedirect('/en/create-piggy-bank/enter-saving-amount/step-3')
        ->assertSessionHasErrors('saving_amount');
})->with([
    'XOF with a fraction' => ['XOF', '10.5'],
    'XAF with a fraction' => ['XAF', '10.50'],
    'EUR with a third decimal' => ['EUR', '10.555'],
    'zero' => ['EUR', '0'],
    'XOF with eleven digits' => ['XOF', '12345678901'],
    'JPY with a fraction' => ['JPY', '10.5'],
    'IDR with cents' => ['IDR', '100.50'],
    'KWD with a third decimal' => ['KWD', '10.555'],
]);

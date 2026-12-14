<?php

use App\Http\Controllers\PiggyBankCreateController;
use Brick\Money\Money;
use Illuminate\Testing\TestResponse;

/**
 * Coming back to the enter-saving-amount step 3 page (Previous on the summary, or a resumed
 * draft) restores the saving amount, so the page's load handler recalculates the cards.
 * The page used to read enter_saving_amount_step3.amount, a key nothing writes, while
 * processEnterSavingAmountStep3() stores saving_amount, so the field always came back empty.
 */
function enterAmountStep3Page(Money $savingAmount): TestResponse
{
    $currency = $savingAmount->getCurrency()->getCurrencyCode();

    return test()
        ->withSession([
            'currency' => $currency,
            'chosen_strategy' => 'enter-saving-amount',
            'pick_date_step1' => [
                'name' => 'Restore',
                'currency' => $currency,
                'price' => Money::of(100000, $currency),
                'starting_amount' => null,
                'preview' => [],
            ],
            'enter_saving_amount_step3' => [
                'saving_amount' => $savingAmount,
                'selected_frequency' => 'months',
                'target_dates' => [],
            ],
        ])
        ->get('/en/create-piggy-bank/enter-saving-amount/step-3');
}

it('restores the whole and cents parts of a saved amount', function () {
    $html = enterAmountStep3Page(Money::of('150.50', 'EUR'))->assertOk()->getContent();

    expect($html)->toMatch('/id="saving_amount_whole"[^>]*value="150"/s')
        ->and($html)->toMatch('/id="saving_amount_cents"[^>]*value="50"/s');
});

it('restores what the saver last typed and chose, not the last Next', function () {
    // The last Next submitted 150.50 with Wednesday and the 5th; since then the saver typed
    // 100 and chose Monday and the 3rd, which only went through the calculation (#233).
    test()->withSession([
        'pick_date_step1' => ['price' => Money::of(100000, 'EUR'), 'starting_amount' => Money::of(0, 'EUR')],
        'enter_saving_amount_step3' => [
            'saving_amount' => Money::of('150.50', 'EUR'),
            'selected_frequency' => 'months',
            'target_dates' => [],
            'weekday' => 3,
            'day_of_month' => 5,
        ],
    ])->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', [
        'saving_amount_whole' => 100,
        'weekday' => 1,
        'day_of_month' => 3,
    ])->assertOk();

    $html = enterAmountStep3Page(Money::of('150.50', 'EUR'))->assertOk()->getContent();

    expect($html)->toMatch('/id="saving_amount_whole"[^>]*value="100"/s')
        ->and($html)->toMatch('/id="saving_amount_cents"[^>]*value="00"/s')
        ->and($html)->toContain('savingDay: {"weekday":1,"day_of_month":3}');
});

it('falls back to the last Next when nothing newer was typed', function () {
    $html = test()->withSession([
        'currency' => 'EUR',
        'chosen_strategy' => 'enter-saving-amount',
        'pick_date_step1' => ['name' => 'Restore', 'currency' => 'EUR', 'price' => Money::of(100000, 'EUR'), 'starting_amount' => null, 'preview' => []],
        'enter_saving_amount_step3' => [
            'saving_amount' => Money::of(200, 'EUR'),
            'selected_frequency' => 'months',
            'target_dates' => [],
            'weekday' => 3,
            'day_of_month' => 5,
        ],
    ])->get('/en/create-piggy-bank/enter-saving-amount/step-3')->assertOk()->getContent();

    expect($html)->toMatch('/id="saving_amount_whole"[^>]*value="200"/s')
        ->and($html)->toContain('savingDay: {"weekday":3,"day_of_month":5}');
});

it('forgets the typed input when the saver cancels', function () {
    test()->withSession([
        PiggyBankCreateController::ENTER_AMOUNT_INPUT_SESSION_KEY => ['saving_amount_whole' => '100', 'saving_amount_cents' => '00', 'weekday' => 1, 'day_of_month' => null],
    ])->post('/en/create-piggy-bank/cancel')->assertRedirect();

    expect(session()->has(PiggyBankCreateController::ENTER_AMOUNT_INPUT_SESSION_KEY))->toBeFalse();
});

it('restores a zero-decimal amount without a cents field', function () {
    $html = enterAmountStep3Page(Money::of(5000, 'XOF'))->assertOk()->getContent();

    expect($html)->toMatch('/id="saving_amount_whole"[^>]*value="5000"/s')
        ->and($html)->not->toContain('id="saving_amount_cents"');
});

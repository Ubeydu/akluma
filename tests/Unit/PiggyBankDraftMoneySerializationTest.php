<?php

namespace Tests\Unit;

use App\Models\PiggyBankDraft;
use Brick\Money\Money;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Drafts saved before #667 stored every Money amount as a JSON number, so the `array` cast
 * hands them back as floats, and brick/money 0.12 onwards rejects a float. These rows are
 * still in production and must keep resuming.
 */
it('resumes a draft row whose amounts were stored as JSON numbers', function () {
    $stored = json_decode('{
        "price": {"amount": 1234.56, "currency": "EUR"},
        "starting_amount": {"amount": 100.25, "currency": "EUR"},
        "whole": {"amount": 1000.0, "currency": "XOF"},
        "target_dates": {"days": {"total_amount": {"amount": {"amount": 1166.55, "currency": "EUR"}}}}
    }', true);

    expect($stored['price']['amount'])->toBeFloat()
        ->and($stored['whole']['amount'])->toBeFloat();

    $session = PiggyBankDraft::deserializeToSession($stored, 'EUR');

    expect($session['price']->isEqualTo(Money::of('1234.56', 'EUR')))->toBeTrue()
        ->and($session['starting_amount']->isEqualTo(Money::of('100.25', 'EUR')))->toBeTrue()
        ->and($session['whole']->isEqualTo(Money::of('1000', 'XOF')))->toBeTrue()
        ->and($session['target_dates']['days']['total_amount']['amount']->isEqualTo(Money::of('1166.55', 'EUR')))->toBeTrue();
});

it('stores amounts as strings and reads them back unchanged', function () {
    $session = [
        'price' => Money::of('1234.50', 'EUR'),
        'whole' => Money::of('1000', 'XOF'),
        'target_dates' => ['days' => ['total_amount' => ['amount' => Money::of('55.50', 'EUR')]]],
        'name' => 'Bike',
    ];

    $serialized = PiggyBankDraft::serializeSessionData($session, 'EUR');

    expect($serialized['price'])->toBe(['amount' => '1234.50', 'currency' => 'EUR'])
        ->and($serialized['whole'])->toBe(['amount' => '1000', 'currency' => 'XOF'])
        ->and($serialized['target_dates']['days']['total_amount']['amount']['amount'])->toBe('55.50')
        ->and($serialized['name'])->toBe('Bike');

    $restored = PiggyBankDraft::deserializeToSession(json_decode(json_encode($serialized), true), 'EUR');

    expect($restored['price']->isEqualTo($session['price']))->toBeTrue()
        ->and($restored['whole']->isEqualTo($session['whole']))->toBeTrue()
        ->and($restored['target_dates']['days']['total_amount']['amount']->isEqualTo(Money::of('55.50', 'EUR')))->toBeTrue()
        ->and($restored['name'])->toBe('Bike');
});

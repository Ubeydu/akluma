<?php

use App\Helpers\CurrencyHelper;
use Carbon\Carbon;

/**
 * The pick-date cards without a chosen saving day (#643, which also decides #764). Each card
 * counts the savings from tomorrow, where the schedule starts, through the target date, and
 * rounds the amount up in whole units to a tidy figure, at least 1 (#12): three-digit amounts
 * to a multiple of 5, longer ones to three significant digits, unless two significant digits
 * leave less extra. The clock is
 * frozen on Wednesday 14 October 2026, the day the owner reproduced a final monthly saving
 * one day after the target.
 */
function pickDateCards(string $amount, string $currency, string $purchaseDate): array
{
    return test()
        ->withSession([
            'pick_date_step1' => [
                'price' => CurrencyHelper::money($amount, $currency),
                'starting_amount' => null,
            ],
        ])
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => $purchaseDate])
        ->assertOk()
        ->json();
}

/**
 * The periods that render a card: the front end hides a single payment.
 *
 * @return list<string>
 */
function shownCards(array $json): array
{
    return array_values(array_filter(
        ['days', 'weeks', 'two_weeks', 'months', 'years'],
        fn (string $period) => ($json[$period]['frequency'] ?? 0) > 1
    ));
}

beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-10-14 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('hides the monthly card when the target is exactly one month away', function () {
    $json = pickDateCards('1200', 'EUR', '2026-11-14');

    // The owner's reproduction: this card read "€600.00 × 2 months" with its final saving on
    // 15 November, a day after the target. Only 15 October fits now.
    expect($json['months']['frequency'])->toBe(1)
        ->and($json['years']['frequency'])->toBe(1)
        ->and($json['days']['frequency'])->toBe(31)
        ->and($json['days']['amount']['amount']['amount'])->toBe('39.00')
        ->and($json['days']['final_saving']['date'])->toBe('2026-11-14')
        ->and($json['weeks']['frequency'])->toBe(5)
        ->and($json['weeks']['amount']['amount']['amount'])->toBe('240.00')
        ->and($json['weeks']['extra_savings']['amount']['amount'])->toBe('0.00')
        ->and($json['weeks']['final_saving']['date'])->toBe('2026-11-12');
});

it('ends a monthly plan before a target exactly two months away', function () {
    $json = pickDateCards('1200', 'EUR', '2026-12-14');

    expect($json['months']['frequency'])->toBe(2)
        ->and($json['months']['amount']['amount']['amount'])->toBe('600.00')
        ->and($json['months']['final_saving']['date'])->toBe('2026-11-15');
});

it('gives twelve monthly savings and no yearly card for a target exactly a year away', function () {
    $json = pickDateCards('1200', 'EUR', '2027-10-14');

    expect($json['months']['frequency'])->toBe(12)
        ->and($json['months']['amount']['amount']['amount'])->toBe('100.00')
        ->and($json['months']['final_saving']['date'])->toBe('2027-09-15')
        ->and($json['years']['frequency'])->toBe(1);
});

it('never puts a final saving after the target date', function (string $purchaseDate) {
    $json = pickDateCards('1200', 'EUR', $purchaseDate);

    foreach (shownCards($json) as $period) {
        expect($json[$period]['final_saving']['date'] <= $purchaseDate)->toBeTrue("$period ends after $purchaseDate");
    }
})->with([
    'tomorrow plus a week' => '2026-10-22',
    'exactly one month' => '2026-11-14',
    'one month and a day' => '2026-11-15',
    'exactly six months' => '2027-04-14',
    'exactly a year' => '2027-10-14',
    'a year and a day' => '2027-10-15',
    'exactly three years' => '2029-10-14',
    'a month end' => '2027-02-28',
]);

it('offers a monthly card for a small goal, which the old cutoffs turned into one payment', function () {
    $json = pickDateCards('300', 'EUR', '2027-10-14');

    expect(shownCards($json))->toBe(['days', 'weeks', 'two_weeks', 'months'])
        ->and($json['months']['amount']['amount']['amount'])->toBe('25.00')
        ->and($json['months']['frequency'])->toBe(12);
});

it('offers the same cards in every currency', function (string $amount, string $currency) {
    $usd = pickDateCards('3000', 'USD', '2027-10-14');
    $json = pickDateCards($amount, $currency, '2027-10-14');

    expect(shownCards($json))->toBe(shownCards($usd));
})->with([
    'yen' => ['300000', 'JPY'],
    'rupiah' => ['50000000', 'IDR'],
    'Kuwaiti dinar' => ['900', 'KWD'],
]);

it('rounds a rupiah plan to three significant digits in whole units', function () {
    $json = pickDateCards('50000000', 'IDR', '2027-10-14');

    // 50,000,000 / 12 is 4,166,667, which rounds up to 4,170,000; 12 of those reach the goal
    // with 40,000 extra, where two significant digits (4,200,000) left 400,000.
    expect($json['months']['amount']['amount']['amount'])->toBe('4170000')
        ->and($json['months']['frequency'])->toBe(12)
        ->and($json['months']['extra_savings']['amount']['amount'])->toBe('40000');
});

it('offers 2,070 a month for 62,000 over 30 months', function () {
    $json = pickDateCards('62000', 'EUR', '2029-04-10');

    // #12's case: 62,000 / 30 is 2,066.67, which two significant digits turned into 2,100 × 30
    // with 1,000 extra. Three digits give 2,070 × 30 with 100 extra, and the yearly card
    // 20,700 × 3 rather than 21,000 × 3.
    expect($json['months']['frequency'])->toBe(30)
        ->and($json['months']['amount']['amount']['amount'])->toBe('2070.00')
        ->and($json['months']['extra_savings']['amount']['amount'])->toBe('100.00')
        ->and($json['years']['frequency'])->toBe(3)
        ->and($json['years']['amount']['amount']['amount'])->toBe('20700.00');
});

it('rounds a three-digit amount up to a multiple of 5', function () {
    $json = pickDateCards('10000', 'EUR', '2027-10-14');

    // 10,000 / 12 is 833.33, so 834 in whole units and 835 as a multiple of 5: 20 extra,
    // where 840 left 80.
    expect($json['months']['frequency'])->toBe(12)
        ->and($json['months']['amount']['amount']['amount'])->toBe('835.00')
        ->and($json['months']['extra_savings']['amount']['amount'])->toBe('20.00');
});

it('keeps the two-significant-digit amount when it leaves less extra', function () {
    $json = pickDateCards('5000', 'EUR', '2027-04-10');

    // 5,000 / 26 is 192.31. A multiple of 5 gives 195, which needs 26 savings and leaves 70
    // extra; 200 reaches the goal in 25 with nothing extra, so 200 wins.
    expect($json['weeks']['amount']['amount']['amount'])->toBe('200.00')
        ->and($json['weeks']['frequency'])->toBe(25)
        ->and($json['weeks']['extra_savings']['amount']['amount'])->toBe('0.00');
});

it('gives 23 weekly savings of 53 for 1,200 over 23 weeks', function () {
    $json = pickDateCards('1200', 'EUR', '2027-03-20');

    expect($json['weeks']['frequency'])->toBe(23)
        ->and($json['weeks']['amount']['amount']['amount'])->toBe('53.00')
        ->and($json['weeks']['final_saving']['date'])->toBe('2027-03-18');
});

it('gives three two-week savings of 400 for 1,200 over a month', function () {
    $json = pickDateCards('1200', 'EUR', '2026-11-14');

    // 15 October, 29 October and 12 November fit on or before 14 November (#1092).
    expect($json['two_weeks']['frequency'])->toBe(3)
        ->and($json['two_weeks']['amount']['amount']['amount'])->toBe('400.00')
        ->and($json['two_weeks']['extra_savings']['amount']['amount'])->toBe('0.00')
        ->and($json['two_weeks']['first_saving']['date'])->toBe('2026-10-15')
        ->and($json['two_weeks']['final_saving']['date'])->toBe('2026-11-12');
});

it('counts a two-week saving that falls exactly on the target date', function (string $purchaseDate, int $expected) {
    expect(pickDateCards('1200', 'EUR', $purchaseDate)['two_weeks']['frequency'])->toBe($expected);
})->with([
    'the day before the third saving' => ['2026-11-11', 2],
    'on the third saving' => ['2026-11-12', 3],
    'the day before the fourth saving' => ['2026-11-25', 3],
    'on the fourth saving' => ['2026-11-26', 4],
]);

it('keeps a tiny daily plan visible at one unit a day', function () {
    $json = pickDateCards('100', 'EUR', '2027-10-14');

    // 100 / 365 is 0.27, lifted to a whole unit, so the plan ends after 100 days.
    expect($json['days']['amount']['amount']['amount'])->toBe('1.00')
        ->and($json['days']['frequency'])->toBe(100);
});

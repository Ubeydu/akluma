<?php

namespace Tests\Unit;

use App\Helpers\CurrencyHelper;
use App\Services\InstalmentSplit;
use Tests\TestCase;

uses(TestCase::class);

/**
 * @return array{count: int, regular: string, regularCount: int, last: string, total: string, even: bool}
 */
function splitOf(string $target, string $amount, string $currency = 'EUR'): array
{
    $split = InstalmentSplit::of(CurrencyHelper::money($target, $currency), CurrencyHelper::money($amount, $currency));

    return [
        'count' => $split->count,
        'regular' => (string) $split->regularAmount->getAmount(),
        'regularCount' => $split->regularCount,
        'last' => (string) $split->lastAmount->getAmount(),
        'total' => (string) $split->total()->getAmount(),
        'even' => $split->isEven(),
    ];
}

test('a target that does not divide evenly ends on a smaller last saving', function () {
    expect(splitOf('1300', '200'))->toBe([
        'count' => 7, 'regular' => '200.00', 'regularCount' => 6, 'last' => '100.00', 'total' => '1300.00', 'even' => false,
    ]);
});

test('a leftover under 25% of the amount is added to the saving before it', function () {
    expect(splitOf('1300', '433.33'))->toBe([
        'count' => 3, 'regular' => '433.33', 'regularCount' => 2, 'last' => '433.34', 'total' => '1300.00', 'even' => false,
    ]);

    expect(splitOf('650', '300'))->toBe([
        'count' => 2, 'regular' => '300.00', 'regularCount' => 1, 'last' => '350.00', 'total' => '650.00', 'even' => false,
    ]);
});

test('a leftover of exactly 25% is its own saving', function () {
    expect(splitOf('650', '200'))->toBe([
        'count' => 4, 'regular' => '200.00', 'regularCount' => 3, 'last' => '50.00', 'total' => '650.00', 'even' => false,
    ]);
});

test('a leftover just under 25% is folded', function () {
    expect(splitOf('649.99', '200'))->toBe([
        'count' => 3, 'regular' => '200.00', 'regularCount' => 2, 'last' => '249.99', 'total' => '649.99', 'even' => false,
    ]);
});

test('a fold never leaves a single saving', function () {
    expect(splitOf('1050', '1000'))->toBe([
        'count' => 2, 'regular' => '1000.00', 'regularCount' => 1, 'last' => '50.00', 'total' => '1050.00', 'even' => false,
    ]);
});

test('a target that divides evenly keeps equal savings', function () {
    expect(splitOf('1200', '200'))->toBe([
        'count' => 6, 'regular' => '200.00', 'regularCount' => 5, 'last' => '200.00', 'total' => '1200.00', 'even' => true,
    ]);
});

test('a zero-decimal currency splits in whole units', function () {
    expect(splitOf('10000', '3000', 'JPY'))->toBe([
        'count' => 4, 'regular' => '3000', 'regularCount' => 3, 'last' => '1000', 'total' => '10000', 'even' => false,
    ]);
});

test('an amount at or above the target gives one saving of the target', function () {
    expect(splitOf('500', '500'))->toBe([
        'count' => 1, 'regular' => '500.00', 'regularCount' => 0, 'last' => '500.00', 'total' => '500.00', 'even' => true,
    ]);

    expect(splitOf('500', '800'))->toBe([
        'count' => 1, 'regular' => '800.00', 'regularCount' => 0, 'last' => '500.00', 'total' => '500.00', 'even' => false,
    ]);
});

<?php

use App\Helpers\CurrencyHelper;
use App\Models\PiggyBank;
use App\Models\User;
use Illuminate\Support\Facades\Validator;

use function Pest\Laravel\actingAs;

/*
 * The add and take-out form on both detail pages posts to the same endpoint,
 * PiggyBankController::addOrRemoveMoney, which validates the amount before it splits by
 * type. These pin which amounts that validation accepts, on both types, so the rules can
 * move to CurrencyHelper::amountRules() (#594) without changing what either page accepts.
 *
 * The scheduled piggy bank has a goal far above every accepted amount, so a valid deposit
 * cannot complete it and the status logic stays out of the picture.
 */

function piggyBankForAmountValidation(User $user, string $type, string $currency): PiggyBank
{
    $factory = PiggyBank::factory()->for($user);

    if ($type === 'classic') {
        $factory = $factory->classic();
    }

    return $factory->create([
        'currency' => $currency,
        'status' => 'active',
        'final_total' => $type === 'classic' ? 0 : 9000000000,
    ]);
}

it('accepts a valid amount on both piggy bank types', function (string $type, string $currency, string $amount) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = piggyBankForAmountValidation($user, $type, $currency);

    actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_add',
            'amount' => $amount,
        ])
        ->assertSuccessful();

    expect($piggyBank->transactions()->count())->toBe(1)
        ->and((float) $piggyBank->transactions()->value('amount'))->toBe((float) $amount);
})->with(['classic', 'scheduled'])->with([
    'whole USD' => ['USD', '10'],
    'one decimal USD' => ['USD', '10.5'],
    'two decimals USD' => ['USD', '10.55'],
    'whole XOF' => ['XOF', '5000'],
]);

it('refuses an invalid amount on both piggy bank types', function (string $type, string $currency, string $amount) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = piggyBankForAmountValidation($user, $type, $currency);

    actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_add',
            'amount' => $amount,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['amount']);

    expect($piggyBank->transactions()->count())->toBe(0);
})->with(['classic', 'scheduled'])->with([
    'zero USD' => ['USD', '0'],
    'below a cent USD' => ['USD', '0.001'],
    'three decimals USD' => ['USD', '10.555'],
    'eleven digits USD' => ['USD', '12345678901'],
    'not a number USD' => ['USD', 'abc'],
    'negative USD' => ['USD', '-5'],
    'one decimal XOF' => ['XOF', '5000.5'],
    'zero cents XOF' => ['XOF', '5000.00'],
    'zero XOF' => ['XOF', '0'],
    'eleven digits XOF' => ['XOF', '12345678901'],
    'eleven digits JPY' => ['JPY', '12345678901'],
    'cents IDR' => ['IDR', '10.50'],
    'third decimal KWD' => ['KWD', '10.555'],
]);

/*
 * Match my bank (#1024) types an account balance, which can be 0. The amount rules take 0
 * only when asked to, so every money move keeps refusing it.
 */
it('takes zero only when the caller allows it', function (string $currency, string $amount) {
    $passes = fn (array $rules): bool => Validator::make(['amount' => $amount], ['amount' => ['required', ...$rules]])->passes();

    expect($passes(CurrencyHelper::amountRules($currency)))->toBeFalse()
        ->and($passes(CurrencyHelper::amountRules($currency, allowZero: true)))->toBeTrue();
})->with([
    'USD 0' => ['USD', '0'],
    'USD 0.00' => ['USD', '0.00'],
    'XOF 0' => ['XOF', '0'],
]);

it('keeps every other amount rule when zero is allowed', function (string $currency, string $amount, bool $valid) {
    $passes = Validator::make(
        ['amount' => $amount],
        ['amount' => ['required', ...CurrencyHelper::amountRules($currency, allowZero: true)]],
    )->passes();

    expect($passes)->toBe($valid);
})->with([
    'two decimals USD' => ['USD', '15150.06', true],
    'three decimals USD' => ['USD', '10.555', false],
    'negative USD' => ['USD', '-1', false],
    'grouped USD' => ['USD', '15,150.06', false],
    'whole XOF' => ['XOF', '5000', true],
    'decimals on XOF' => ['XOF', '5000.50', false],
    'eleven digits' => ['USD', '12345678901', false],
]);

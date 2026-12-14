<?php

use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * Amounts print at the app's decimals from config/currencies.php (#643), which differ from
 * brick's and the browser's ISO digits for currencies such as KWD (3 in ISO, 2 here) and IDR
 * (2 in ISO, 0 here). The remaining amount carries the app's decimals for the JavaScript that
 * reformats it after a saving is ticked.
 */
it('prints a scheduled piggy bank at the app decimals', function (string $currency, float $price, string $notShown, string $decimals) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'currency' => $currency,
        'price' => $price,
        'starting_amount' => 0,
        'final_total' => $price,
        'uptodate_final_total' => null,
    ]);

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee(MoneyFormatHelper::format($price, $currency), false)
        ->assertDontSee($notShown, false)
        ->assertSee('data-decimals="'.$decimals.'"', false);
})->with([
    'KWD with two decimals, not three' => ['KWD', 1500.5, '1,500.500', '2'],
    'IDR in whole units' => ['IDR', 1500000, '1,500,000.00', '0'],
]);

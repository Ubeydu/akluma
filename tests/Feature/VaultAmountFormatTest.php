<?php

use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\User;
use App\Models\Vault;

use function Pest\Laravel\actingAs;

/**
 * Vault amounts use the currency's own decimals and the page's separators, with the code
 * after the figure (#908). They were printed with number_format(..., 2) before.
 */
function piggyBankWithBalance(User $user, string $currency, float $balance, array $attributes = []): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create(array_merge([
        'user_id' => $user->id,
        'status' => 'active',
        'currency' => $currency,
        'starting_amount' => 0,
        'final_total' => $balance * 2,
        'uptodate_final_total' => $balance * 2,
    ], $attributes));

    $piggyBank->transactions()->create([
        'user_id' => $user->id,
        'type' => 'manual_add',
        'amount' => $balance,
    ]);

    return $piggyBank;
}

it('prints a JPY vault total, balance and goal without decimals', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $vault = Vault::factory()->for($user)->create();
    piggyBankWithBalance($user, 'JPY', 1000, ['vault_id' => $vault->id]);

    actingAs($user)->get('/en/vaults/'.$vault->id)
        ->assertOk()
        ->assertSee('1,000 JPY')
        ->assertSee('2,000 JPY')
        ->assertDontSee('1,000.00')
        ->assertDontSee('2,000.00');
});

it('prints a JPY total without decimals on the vaults list card', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $vault = Vault::factory()->for($user)->create();
    piggyBankWithBalance($user, 'JPY', 1000, ['vault_id' => $vault->id]);

    actingAs($user)->get('/en/vaults')
        ->assertOk()
        ->assertSee('1,000 JPY')
        ->assertDontSee('1,000.00');
});

it('prints an unconnected piggy bank in the picker with its currency decimals', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $vault = Vault::factory()->for($user)->create();
    $piggyBank = piggyBankWithBalance($user, 'JPY', 1000);

    actingAs($user)->get('/en/vaults/'.$vault->id)
        ->assertOk()
        ->assertViewHas('formattedPiggyBanks', fn ($items) => $items->first()['display'] === $piggyBank->name.' #'.$piggyBank->id.' (1,000 JPY)');
});

it('uses French separators on a French vault page', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'fr']);
    $vault = Vault::factory()->for($user)->create();
    piggyBankWithBalance($user, 'EUR', 1234.5, ['vault_id' => $vault->id]);

    app()->setLocale('fr');
    $expected = MoneyFormatHelper::formatAmount(1234.5, 'EUR');

    expect($expected)->toContain(',50');

    actingAs($user)->get('/fr/coffres-forts/'.$vault->id)
        ->assertOk()
        ->assertSee($expected.' EUR')
        ->assertDontSee('1,234.50');
});

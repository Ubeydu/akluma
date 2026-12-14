<?php

use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * The searchable currency picker (#643): the Profile page's Currency section replaces the
 * switcher that sat in the user menu and the mobile menu, and switches through the same
 * global.currency.switch route.
 *
 * @return array{currencies: list<array{code: string, name: string}>, suggested: list<string>, selected: string}
 */
function pickerData(string $html): array
{
    // @js() renders JSON.parse('...') with the quotes escaped as \u0022.
    preg_match("/x-data=\"currencyPicker\(JSON\.parse\('(.*?)'\)\)\"/s", $html, $match);

    return json_decode(json_decode('"'.html_entity_decode($match[1], ENT_QUOTES).'"'), true);
}

it('shows the account currency on Profile with every currency to pick from', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['currency' => 'KWD']);

    $html = actingAs($user)->get('/en/profile')->assertOk()->getContent();
    $data = pickerData($html);

    expect($data['selected'])->toBe('KWD')
        ->and($data['currencies'])->toHaveCount(152)
        ->and($data['suggested'])->toBe(['KWD', 'USD', 'EUR', 'GBP'])
        ->and($html)->toContain('name="currency" value="KWD"');
});

it('does not repeat a suggestion that is already the chosen currency', function () {
    $user = User::factory()->create(['currency' => 'EUR']);

    $data = pickerData(actingAs($user)->get('/en/profile')->getContent());

    expect($data['suggested'])->toBe(['EUR', 'USD', 'GBP']);
});

it('sorts the currencies by their name in the page language', function () {
    $user = User::factory()->create(['currency' => 'EUR']);

    $names = array_column(pickerData(actingAs($user)->get('/fr/profil')->getContent())['currencies'], 'name');
    $sorted = $names;
    (new Collator('fr'))->sort($sorted);

    expect($names)->toBe($sorted)
        ->and($names)->toContain('yen japonais');
});

it('no longer offers a currency switch in the menus', function () {
    $user = User::factory()->create();

    actingAs($user)->get('/en/dashboard')
        ->assertOk()
        ->assertDontSee('currency/switch', false);
});

it('switches the account currency to any listed currency', function () {
    $user = User::factory()->create(['currency' => 'EUR']);

    actingAs($user)
        ->from('/en/profile')
        ->get('/currency/switch/JPY')
        ->assertRedirect('/en/profile');

    expect($user->fresh()->currency)->toBe('JPY')
        ->and(session('currency'))->toBe('JPY');
});

it('refuses a code that is not listed', function () {
    $user = User::factory()->create(['currency' => 'EUR']);

    actingAs($user)->from('/en/profile')->get('/currency/switch/XAU');

    expect($user->fresh()->currency)->toBe('EUR');
});

it('suggests the currencies of the saver\'s piggy banks, newest first, up to five', function () {
    $user = User::factory()->create(['currency' => 'EUR']);

    foreach (['XOF', 'JPY', 'EUR', 'CAD', 'INR'] as $currency) {
        PiggyBank::factory()->for($user)->create(['currency' => $currency]);
    }

    // Newest first: INR, CAD, EUR (already chosen), JPY, then XOF falls past the fifth place.
    $data = pickerData(actingAs($user)->get('/en/profile')->getContent());

    expect($data['suggested'])->toBe(['EUR', 'INR', 'CAD', 'JPY', 'XOF']);
});

it('fills the suggestions with USD, EUR and GBP after the piggy bank currencies', function () {
    $user = User::factory()->create(['currency' => 'EUR']);
    PiggyBank::factory()->for($user)->create(['currency' => 'JPY']);

    $data = pickerData(actingAs($user)->get('/en/profile')->getContent());

    expect($data['suggested'])->toBe(['EUR', 'JPY', 'USD', 'GBP']);
});

it('leaves another saver\'s piggy banks out of the suggestions', function () {
    $user = User::factory()->create(['currency' => 'EUR']);
    PiggyBank::factory()->for(User::factory())->create(['currency' => 'JPY']);

    $data = pickerData(actingAs($user)->get('/en/profile')->getContent());

    expect($data['suggested'])->toBe(['EUR', 'USD', 'GBP']);
});

it('replaces the currency select with the picker on every form', function (string $path) {
    $user = User::factory()->create(['currency' => 'KWD']);

    $html = actingAs($user)->get($path)->assertOk()->getContent();
    $data = pickerData($html);

    expect($data['selected'])->toBe('KWD')
        ->and($data['currencies'])->toHaveCount(152)
        ->and($html)->not->toMatch('/<select[^>]*name="currency"/');
})->with([
    'scheduled step 1' => '/en/create-piggy-bank/step-1',
    'classic form' => '/en/create-piggy-bank/classic',
    'profile, both pickers' => '/en/profile',
]);

it('stores a classic piggy bank in a newly listed currency', function (string $currency, string $target) {
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'New currency',
            'currency' => $currency,
            'classic_target' => $target,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(PiggyBank::where('user_id', $user->id)->firstOrFail())
        ->currency->toBe($currency)
        ->and((float) PiggyBank::where('user_id', $user->id)->firstOrFail()->classic_target)->toBe((float) $target);
})->with([
    'Kuwaiti dinar with cents' => ['KWD', '100.50'],
    'yen in whole units' => ['JPY', '30000'],
]);

it('stores an income in a newly listed currency', function () {
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/profile/income', [
            'currency' => 'JPY',
            'period' => 'months',
            'amount_whole' => '300000',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/en/profile');

    expect($user->incomes()->firstOrFail())->currency->toBe('JPY');
});

<?php

use App\Helpers\CurrencyHelper;
use App\Models\PiggyBank;
use App\Models\User;
use Brick\Money\Money;

use function Pest\Laravel\actingAs;

/**
 * Where Akluma takes fewer decimals than a currency officially has, the saver is told
 * (#643, Decision 11): one generic sentence for whole units (SEK and the other currencies
 * whose cents are not used in cash) and one for at most 2 decimals (KWD and the other
 * 3-decimal currencies). A currency with no cents at all, such as JPY, gets no sentence.
 */
function visibleDecimalsNote(string $html): ?string
{
    if (preg_match('/<p data-decimals-note([^>]*)>([^<]*)<\/p>/', $html, $match) && ! str_contains($match[1], 'hidden')) {
        return trim($match[2]);
    }

    return null;
}

it('names the sentence for each kind of cut', function (string $code, ?string $key) {
    app()->setLocale('en');

    expect(CurrencyHelper::decimalsNote($code))->toBe($key === null ? null : __($key));
})->with([
    'Swedish krona, cash cents' => ['SEK', 'currency_decimals_note_whole'],
    'rupiah, cash cents' => ['IDR', 'currency_decimals_note_whole'],
    'Iraqi dinar, 3 in ISO and 0 here' => ['IQD', 'currency_decimals_note_whole'],
    'Kuwaiti dinar, 3 in ISO' => ['KWD', 'currency_decimals_note_two'],
    'yen, no cents at all' => ['JPY', null],
    'CFA franc, no cents at all' => ['XOF', null],
    'euro, nothing cut' => ['EUR', null],
    'gold, not listed' => ['XAU', null],
]);

it('carries both sentences in every locale', function (string $locale) {
    $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

    foreach (['currency_decimals_note_whole', 'currency_decimals_note_two'] as $key) {
        expect($strings)->toHaveKey($key)
            ->and($strings[$key])->not->toContain('—');
    }
})->with(['en', 'fr', 'tr']);

it('shows the sentence on every amount entry', function (string $currency, ?string $key, Closure $page) {
    app()->setLocale('en');
    $user = User::factory()->create(['currency' => $currency, 'language' => 'en']);

    $html = $page($user, $currency)->assertOk()->getContent();

    expect(visibleDecimalsNote($html))->toBe($key === null ? null : __($key));
})->with([
    'SEK' => ['SEK', 'currency_decimals_note_whole'],
    'KWD' => ['KWD', 'currency_decimals_note_two'],
    'JPY' => ['JPY', null],
    'EUR' => ['EUR', null],
])->with([
    'scheduled step 1' => fn (User $user) => actingAs($user)->get('/en/create-piggy-bank/step-1'),
    'classic form' => fn (User $user) => actingAs($user)->get('/en/create-piggy-bank/classic'),
    'income form' => fn (User $user) => actingAs($user)->get('/en/profile'),
    'enter-amount step 3' => fn (User $user, string $currency) => actingAs($user)
        ->withSession([
            'currency' => $currency,
            'chosen_strategy' => 'enter-saving-amount',
            'pick_date_step1' => [
                'name' => 'Note',
                'currency' => $currency,
                'price' => Money::of(100000, $currency),
                'starting_amount' => null,
                'preview' => [],
            ],
        ])
        ->get('/en/create-piggy-bank/enter-saving-amount/step-3'),
    'scheduled piggy bank' => fn (User $user, string $currency) => actingAs($user)
        ->get('/en/piggy-banks/'.PiggyBank::factory()->for($user)->create([
            'type' => 'scheduled', 'status' => 'active', 'currency' => $currency,
        ])->id),
    'classic piggy bank' => fn (User $user, string $currency) => actingAs($user)
        ->get('/en/piggy-banks/'.PiggyBank::factory()->for($user)->classic()->create([
            'status' => 'active', 'currency' => $currency,
        ])->id),
]);

it('gives the sentence as the error when a saver types cents the app does not take', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['status' => 'active', 'currency' => 'SEK']);

    actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_add',
            'amount' => '49.50',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount' => __('currency_decimals_note_whole')]);
});

it('keeps the plain format error for a currency with nothing cut', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['status' => 'active', 'currency' => 'JPY']);

    $response = actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_add',
            'amount' => '49.50',
        ])
        ->assertUnprocessable();

    expect($response->json('errors.amount.0'))->not->toBe(__('currency_decimals_note_whole'));
});

<?php

use App\Models\User;
use App\Models\UserIncome;
use Brick\Money\Money;

use function Pest\Laravel\actingAs;

/**
 * The two summary pages (#76): a fourth Financial Summary card when an income row matches
 * the piggy bank currency and the chosen frequency, a warning naming the missing period
 * and currency for a signed-in user with no matching row, and nothing for a daily
 * frequency or a guest. These pages had no feature test before; the fixtures carry every
 * key the controllers index into without a guard.
 */
beforeEach(function () {
    $this->withoutVite();
    app()->setLocale('en');
});

function summaryStep1(): array
{
    return [
        'name' => 'Trip',
        'currency' => 'EUR',
        'price' => Money::of(6000, 'EUR'),
        'starting_amount' => Money::of(0, 'EUR'),
        'preview' => [],
    ];
}

/**
 * @return array<string, mixed>
 */
function pickDateSummarySession(string $frequency, int $periodicAmount, int $periods): array
{
    $amount = Money::of($periodicAmount, 'EUR');
    $total = $amount->multipliedBy($periods);

    return [
        'pick_date_step1' => summaryStep1(),
        'pick_date_step3' => [
            'date' => now()->addYears(2)->toDateString(),
            'selected_frequency' => $frequency,
            'calculations' => [
                $frequency => [
                    'frequency' => $periods,
                    'message' => null,
                    'amount' => ['amount' => $amount, 'formatted_value' => $amount->formatToLocale('en')],
                    'target_amount' => ['amount' => Money::of(6000, 'EUR'), 'formatted_value' => '€6,000.00'],
                    'extra_savings' => ['amount' => $total->minus(Money::of(6000, 'EUR')), 'formatted_value' => '€0.00'],
                    'total_savings' => ['amount' => $total, 'formatted_value' => $total->formatToLocale('en')],
                ],
            ],
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function enterAmountSummarySession(string $frequency, int $periodicAmount, int $periods): array
{
    $amount = Money::of($periodicAmount, 'EUR');
    $total = $amount->multipliedBy($periods);

    return [
        'pick_date_step1' => summaryStep1(),
        'enter_saving_amount_step3' => [
            'saving_amount' => $amount,
            'selected_frequency' => $frequency,
            'target_dates' => [
                $frequency => [
                    'periods' => $periods,
                    'target_date_raw' => now()->addYears(2)->toDateString(),
                    'target_date' => now()->addYears(2)->format('m/d/Y'),
                    'saving_amount' => ['amount' => $amount, 'formatted_value' => $amount->formatToLocale('en')],
                    'total_amount' => ['amount' => $total, 'formatted_value' => $total->formatToLocale('en')],
                ],
            ],
        ],
    ];
}

$pages = [
    'pick-date' => ['/en/create-piggy-bank/pick-date/show-summary', 'pickDateSummarySession'],
    'enter-saving-amount' => ['/en/create-piggy-bank/enter-saving-amount/show-summary', 'enterAmountSummarySession'],
];

it('shows a fourth card with the share when an income row matches', function (string $url, string $session) {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'months', 'amount' => 4000]);

    // 250 a month against 4,000 a month.
    actingAs($user)
        ->withSession($session('months', 250, 24))
        ->get($url)
        ->assertOk()
        ->assertSeeInOrder(['Financial Summary', 'Share of your monthly income', '6%'])
        ->assertDontSee('enter your monthly income');
})->with($pages);

it('shows a warning naming the period and the currency when no row matches', function (string $url, string $session) {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'USD', 'period' => 'months', 'amount' => 4000]);

    actingAs($user)
        ->withSession($session('months', 250, 24))
        ->get($url)
        ->assertOk()
        ->assertSee('enter your monthly income in EUR on your', false)
        ->assertSee('>profile page</a>', false)
        ->assertDontSee('Share of your monthly income');
})->with($pages);

it('shows neither the card nor the warning for a daily frequency', function (string $url, string $session) {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'months', 'amount' => 4000]);

    actingAs($user)
        ->withSession($session('days', 10, 600))
        ->get($url)
        ->assertOk()
        ->assertDontSee('Share of your')
        ->assertDontSee('as a share of your income');
})->with($pages);

it('shows neither the card nor the warning to a guest', function (string $url, string $session) {
    $this->withSession($session('months', 250, 24))
        ->get($url)
        ->assertOk()
        ->assertDontSee('Share of your')
        ->assertDontSee('as a share of your income');
})->with($pages);

it('renders the below-one form when the share rounds to zero', function (string $url, string $session) {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'years', 'amount' => 9999999]);

    actingAs($user)
        ->withSession($session('years', 3000, 2))
        ->get($url)
        ->assertOk()
        ->assertSee('Share of your yearly income')
        ->assertSee('&lt;1%', false);
})->with($pages);

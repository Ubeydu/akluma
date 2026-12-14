<?php

use App\Models\PiggyBank;
use App\Models\PremiumGrant;
use App\Models\ScheduledSaving;
use App\Models\User;
use Brick\Money\Money;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\patch;
use function Pest\Laravel\patchJson;

/*
 * The Statistics page and the saving load (#722) once the paid plan launches (#951): a
 * signed-in user without premium is refused, guests keep the example page, and each
 * feature follows its own tier. These users hold no Premium grant (#984).
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
    config()->set('features.premium_enforced', true);
});

afterEach(function () {
    Carbon::setTestNow();
});

function statisticsLockUser(): User
{
    $user = User::factory()->create(['language' => 'en', 'timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR', 'selected_frequency' => 'months']);
    ScheduledSaving::factory()->for($piggyBank)->create(['saving_date' => '2026-10-20', 'amount' => 100]);

    return $user;
}

it('refuses the Statistics page to a user without premium and says why over the blurred example', function () {
    actingAs(statisticsLockUser());

    get('/en/statistics')->assertForbidden()
        ->assertSee('Statistics is a Premium feature.')
        ->assertSee('Statistics needs Premium')
        ->assertSee('data-feature-locked', false)
        ->assertSee('aria-hidden="true" inert', false)
        ->assertSee('With Premium, you see what your plans ask for this month, per week and over the next 12 months.')
        ->assertSee('You also see the money you put in and took out each week, month and year.')
        ->assertSee('data-statistics-currency="USD"', false)
        ->assertDontSee('data-statistics-currency="EUR"', false)
        ->assertSee('id="saving-load"', false)
        ->assertSee('data-saving-load-currency="USD"', false)
        ->assertDontSee('data-saving-load-currency="EUR"', false)
        ->assertDontSee('id="statistics-year"', false);
});

it('keeps the guest example page open', function () {
    get('/en/statistics')->assertOk()
        ->assertSee('data-saving-load', false)
        ->assertDontSee('data-feature-locked', false);
});

it('refuses to save Statistics preferences without premium', function () {
    $user = statisticsLockUser();
    actingAs($user);

    patch('/en/statistics/preferences', ['period' => 'week'])->assertForbidden();
    patchJson('/en/statistics/series', ['visible' => ['in']])->assertForbidden();

    expect($user->fresh()->statistics_hidden_series)->toBeNull();
});

it('shows the saving load on the locked page when only Statistics is premium', function () {
    config()->set('features.tiers.saving_load', 'free');
    actingAs(statisticsLockUser());

    get('/en/statistics')->assertForbidden()
        ->assertSee('data-saving-load-currency="EUR"', false)
        ->assertDontSee('data-saving-load-currency="USD"', false)
        ->assertSee('data-feature-locked', false)
        ->assertSee('With Premium, you see the money you put in and took out each week, month and year.')
        ->assertDontSee('With Premium, you see what your plans ask for');
});

it('hides the saving load on an open Statistics page when only the saving load is premium', function () {
    config()->set('features.tiers.statistics', 'free');
    actingAs(statisticsLockUser());

    get('/en/statistics')->assertOk()
        ->assertSee('id="statistics-year"', false)
        ->assertDontSee('data-saving-load', false)
        ->assertDontSee('data-feature-locked', false);
});

function statisticsLockStep3(string $strategy): string
{
    return test()->withSession([
        'chosen_strategy' => $strategy,
        'pick_date_step1' => [
            'name' => 'New plan',
            'currency' => 'EUR',
            'price' => Money::of(1200, 'EUR'),
            'starting_amount' => null,
            'link' => null,
            'details' => null,
            'preview' => [],
        ],
    ])->get("/en/create-piggy-bank/{$strategy}/step-3")->assertOk()->getContent();
}

it('blurs a row of zeros in place of the step 3 amount without premium', function (string $strategy) {
    actingAs(statisticsLockUser());

    expect(statisticsLockStep3($strategy))
        ->toContain('data-saving-load-line')
        ->toContain('<span class="select-none font-semibold text-gray-900 blur-sm" aria-hidden="true">€000.00</span><span class="sr-only">hidden, Premium feature</span>')
        ->toContain('Premium shows this amount and where it comes from.')
        ->toContain('hover:text-indigo-800">See what Premium shows</a>')
        ->not->toContain('hover:text-indigo-800">See the breakdown on Statistics</a>')
        ->not->toContain('€100.00');
})->with(['pick-date', 'enter-saving-amount']);

it('shows no locked step 3 line when the plans ask nothing this month', function () {
    actingAs(User::factory()->create(['language' => 'en', 'timezone' => 'UTC']));

    expect(statisticsLockStep3('pick-date'))->not->toContain('data-saving-load-line');
});

it('sells Premium on the locked card: the prices, Get Premium and the refund line, behind data-purchase', function () {
    actingAs(statisticsLockUser());

    $content = get('/en/statistics')->assertForbidden()->getContent();
    $card = substr($content, strpos($content, 'data-feature-locked'));

    expect($card)->toContain('$2.99</span> a month, or $19.99 a year')
        ->and($card)->toContain('Get Premium')
        ->and($card)->toContain('Cancel at any time. Full refund within 30 days.')
        ->and($card)->toMatch('#<div data-purchase[^>]*>\s*<p[^>]*><span[^>]*>\$2\.99#')
        ->and($content)->toContain('Statistics is a Premium feature.');
});

it('tells a user with Premium that Statistics is included, with no way to buy', function () {
    $user = statisticsLockUser();
    $user->premiumGrants()->create(PremiumGrant::factory()->raw(['user_id' => $user->id]));
    actingAs($user);

    get('/en/statistics')->assertOk()
        ->assertSee('Statistics is included in your Premium.')
        ->assertDontSee('Statistics is a Premium feature.')
        ->assertDontSee('Get Premium')
        ->assertDontSee('See Premium plans');
});

it('offers guests a link to the plans under the sign-up button', function () {
    $content = get('/en/statistics')->assertOk()->getContent();
    $signUp = strpos($content, 'Create a free account');

    expect($content)->toContain('See Premium plans')
        ->and(strpos($content, 'See Premium plans'))->toBeGreaterThan($signUp)
        ->and($content)->not->toContain('Get Premium');
});

it('shows guests no link to the plans while selling is off', function () {
    config()->set('features.premium_enforced', false);

    get('/en/statistics')->assertOk()->assertDontSee('See Premium plans');
});

<?php

namespace Tests\Unit;

use App\Models\User;
use App\Models\UserIncome;
use App\Services\IncomePercentageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Pins the arithmetic and the wording of IncomePercentageService (#76).
 *
 * The rules under test: a saving amount is divided only by the income declared for the
 * same currency and the same period, never by a converted figure; the result is a whole
 * number with no cap; a positive share that rounds to zero renders in each locale's own
 * below-one form; and every null path stays null rather than falling back to another row.
 * Wording is asserted against literal text, never against __() of the same key.
 */
function incomeUser(string $currency, string $period, float $amount): User
{
    $user = User::factory()->create();

    UserIncome::factory()->create([
        'user_id' => $user->id,
        'currency' => $currency,
        'period' => $period,
        'amount' => $amount,
    ]);

    return $user;
}

it('divides a saving amount by the income declared for the same period', function (string $period, float $income, float $amount, int $expected) {
    $user = incomeUser('EUR', $period, $income);

    expect((new IncomePercentageService)->shareFor($user, 'EUR', $period, $amount))->toBe($expected);
})->with([
    'weekly' => ['weeks', 1000, 200, 20],
    'monthly' => ['months', 4000, 600, 15],
    'yearly' => ['years', 40000, 800, 2],
]);

it('does not cap a share above one hundred percent', function () {
    expect((new IncomePercentageService)->percent(3000, 1000))->toBe(300);
});

it('rounds to the nearest whole percent', function () {
    $service = new IncomePercentageService;

    expect($service->percent(494, 1000))->toBe(49)
        ->and($service->percent(495, 1000))->toBe(50)
        ->and($service->percent(4, 1000))->toBe(0);
});

it('returns null when the income is not positive', function () {
    $service = new IncomePercentageService;

    expect($service->percent(100, 0))->toBeNull()
        ->and($service->percent(100, -5))->toBeNull();
});

it('returns null for a period with no row, for a daily period, and for another currency', function () {
    $user = incomeUser('EUR', 'months', 4000);
    $service = new IncomePercentageService;

    expect($service->shareFor($user, 'EUR', 'weeks', 100))->toBeNull()
        ->and($service->shareFor($user, 'EUR', 'days', 100))->toBeNull()
        ->and($service->shareFor($user, 'USD', 'months', 100))->toBeNull()
        ->and($service->shareFor($user, 'EUR', 'months', 100))->toBe(3);
});

it('reads the amount back as a float from the decimal column', function () {
    $user = incomeUser('XOF', 'weeks', 25000);

    expect((new IncomePercentageService)->incomeFor($user, 'XOF', 'weeks'))->toBe(25000.0);
});

it('renders the percent with the sign where the locale puts it', function (string $locale, string $expected) {
    app()->setLocale($locale);

    expect((new IncomePercentageService)->percentText(25))->toBe($expected);
})->with([
    'en' => ['en', '25%'],
    'tr' => ['tr', '%25'],
    'fr' => ['fr', '25 %'],
]);

it('renders a share that rounds to zero in the below-one form', function (string $locale, string $expected) {
    app()->setLocale($locale);

    expect((new IncomePercentageService)->percentText(0))->toBe($expected);
})->with([
    'en' => ['en', '<1%'],
    'tr' => ['tr', '<%1'],
    'fr' => ['fr', '<1 %'],
]);

it('names the period in the label and not in the value', function () {
    app()->setLocale('en');
    $service = new IncomePercentageService;

    expect($service->shareLabel('months'))->toBe('Share of your monthly income')
        ->and($service->percentText(15))->toBe('15%');
});

it('names the currency and links the profile page in the missing-income warning', function () {
    app()->setLocale('en');

    $warning = (new IncomePercentageService)->missingIncomeWarning('EUR', 'months');

    expect($warning)->toContain('enter your monthly income in EUR')
        ->and($warning)->toContain('href="'.localizedRoute('localized.profile.edit').'"')
        ->and($warning)->toContain('>profile page</a>');
});

it('gives no warning for a daily period or a currency outside the configured list', function () {
    app()->setLocale('en');
    $service = new IncomePercentageService;

    expect($service->missingIncomeWarning('EUR', 'days'))->toBeNull()
        ->and($service->missingIncomeWarning('XAU', 'months'))->toBeNull();
});

it('carries every service key in all three locale files', function (string $locale) {
    $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

    foreach ([
        'income_period_weeks', 'income_period_months', 'income_period_years',
        'income_percent_value', 'income_percent_below_one',
        'income_share_label',
        'income_share_missing_weeks', 'income_share_missing_months', 'income_share_missing_years',
        'income_share_missing_link', 'income_share_missing_list_one', 'income_share_missing_list_many', 'income_share_and',
    ] as $key) {
        expect($strings)->toHaveKey($key);
        expect($strings[$key])->not->toContain('—');
    }
})->with(['en', 'tr', 'fr']);

it('joins the missing periods in the locale\'s own way for the step-3 warning', function (string $locale, array $periods, string $expected) {
    app()->setLocale($locale);

    $warning = (new IncomePercentageService)->missingIncomePeriodsWarning('EUR', $periods);

    expect($warning)->toContain($expected)
        ->and($warning)->toContain('EUR')
        ->and($warning)->toContain('href="'.localizedRoute('localized.profile.edit').'"');
})->with([
    'en one' => ['en', ['months'], 'enter your monthly income in EUR'],
    'en two' => ['en', ['months', 'years'], 'enter your monthly and yearly income in EUR'],
    'en three' => ['en', ['weeks', 'months', 'years'], 'enter your weekly, monthly and yearly income in EUR'],
    'en order is canonical whatever the input order' => ['en', ['years', 'weeks'], 'enter your weekly and yearly income in EUR'],
    'tr one' => ['tr', ['months'], 'EUR cinsinden aylık gelirini gir'],
    'tr two' => ['tr', ['months', 'years'], 'EUR cinsinden aylık ve yıllık gelirini gir'],
    'fr one is singular' => ['fr', ['months'], 'saisissez votre revenu mensuel en EUR'],
    'fr many is plural' => ['fr', ['weeks', 'months', 'years'], 'saisissez vos revenus hebdomadaire, mensuel et annuel en EUR'],
]);

it('gives no step-3 warning when nothing is missing, for days only, or for an unlisted currency', function () {
    app()->setLocale('en');
    $service = new IncomePercentageService;

    expect($service->missingIncomePeriodsWarning('EUR', []))->toBeNull()
        ->and($service->missingIncomePeriodsWarning('EUR', ['days']))->toBeNull()
        ->and($service->missingIncomePeriodsWarning('XAU', ['months']))->toBeNull();
});

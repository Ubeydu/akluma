<?php

use App\Models\PiggyBank;
use App\Models\User;
use Brick\Money\Money;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/**
 * A first saving date from step 1 (#887) through step 3 and the summary to the created
 * schedule, driving the real endpoints in wizard order. The clock is frozen on Thursday
 * 8 October 2026 at noon UTC, and the first saving date is Monday 1 March 2027.
 */
function firstSavingDateWizardStep1(string $strategy, ?string $startDate = '2027-03-01'): array
{
    return [
        'chosen_strategy' => $strategy,
        'pick_date_step1' => [
            'name' => 'First saving date',
            'currency' => 'EUR',
            'price' => Money::of(1200, 'EUR'),
            'starting_amount' => null,
            'link' => null,
            'details' => null,
            'preview' => [],
            'start_date' => $startDate,
        ],
    ];
}

function firstSavingDateEnterAmountStep3(string $frequency, array $savingDay = []): void
{
    $json = test()
        ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', [
            'saving_amount_whole' => 100,
            ...$savingDay,
        ])
        ->assertOk()
        ->json();

    test()->post('/en/create-piggy-bank/enter-saving-amount/process-step-3', [
        'selected_frequency' => $frequency,
        'saving_amount' => '100.00',
        'target_dates' => json_encode($json['options']),
        'weekday' => $savingDay['weekday'] ?? '',
        'day_of_month' => $savingDay['day_of_month'] ?? '',
    ])->assertSessionHasNoErrors();
}

function firstSavingDateCreatedDates(): array
{
    return PiggyBank::latest('id')->first()->scheduledSavings()->orderBy('saving_number')->pluck('saving_date')
        ->map(fn ($date) => Carbon::parse($date)->toDateString())
        ->all();
}

beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-10-08 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('creates an enter-amount schedule that starts on the first saving date', function (string $frequency, string $last) {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingDateWizardStep1('enter-saving-amount'));

    firstSavingDateEnterAmountStep3($frequency);
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')
        ->assertOk()
        ->assertDontSee('The first saving date you picked has passed');
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $dates = firstSavingDateCreatedDates();

    expect($dates[0])->toBe('2027-03-01')
        ->and(end($dates))->toBe($last);
})->with([
    'days' => ['days', '2027-03-12'],
    'weeks' => ['weeks', '2027-05-17'],
    'two weeks' => ['two_weeks', '2027-08-02'],
    'months' => ['months', '2028-02-01'],
    'years' => ['years', '2038-03-01'],
]);

it('creates an enter-amount schedule on the first chosen day on or after the first saving date', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingDateWizardStep1('enter-saving-amount'));

    firstSavingDateEnterAmountStep3('months', ['day_of_month' => 15]);
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    expect(firstSavingDateCreatedDates()[0])->toBe('2027-03-15');
});

it('creates a pick-date schedule that starts on the first saving date', function (string $frequency) {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingDateWizardStep1('pick-date'));

    $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => '2028-06-01'])
        ->assertOk();
    $this->postJson('/create-piggy-bank/pick-date/store-frequency', ['frequency_type' => $frequency])->assertOk();
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/pick-date/store')->assertRedirect();

    $dates = firstSavingDateCreatedDates();

    expect($dates[0])->toBe('2027-03-01')
        ->and(end($dates) <= '2028-06-01')->toBeTrue();
})->with(['days', 'weeks', 'two_weeks', 'months', 'years']);

it('falls back to today with a notice when the first saving date has passed', function (string $strategy) {
    // A draft saved with 5 October and resumed on 8 October
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingDateWizardStep1($strategy, '2026-10-05'));

    if ($strategy === 'enter-saving-amount') {
        firstSavingDateEnterAmountStep3('weeks');
    } else {
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => '2027-03-20'])
            ->assertOk();
        $this->postJson('/create-piggy-bank/pick-date/store-frequency', ['frequency_type' => 'weeks'])->assertOk();
    }

    $this->get("/en/create-piggy-bank/{$strategy}/show-summary")
        ->assertOk()
        ->assertSee('Your plan now starts today, the day you came back to it.');

    expect(collect(session('payment_schedule'))->first()['date'])->toBe('2026-10-08');
})->with(['enter-saving-amount', 'pick-date']);

<?php

use App\Enums\SkipChoice;
use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ScheduledSavingSkipService;
use App\Services\ScheduleForecastService;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * The forecast strip at the top of the schedule (#655).
 *
 * Assertions anchor on ids, classes and data attributes rather than whole tags, because a
 * dev-mode tool injects data-source into rendered elements (dev-notes/testing-reference.md).
 */
beforeEach(function () {
    Carbon::setTestNow('2026-10-08 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * An active monthly EUR piggy bank with savings of 100.00 due on the 23rd from Oct 2026,
 * all pending, nothing in the ledger, and a goal of 100.00 per saving.
 *
 * @return array{0: User, 1: PiggyBank, 2: array<int, ScheduledSaving>}
 */
function forecastPiggyBank(string $status = 'active', string $language = 'en', int $savingCount = 3): array
{
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => $language]);

    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => $status,
        'selected_frequency' => 'months',
        'currency' => 'EUR',
        'starting_amount' => null,
        'final_total' => 100 * $savingCount,
    ]);

    $dates = collect(range(0, $savingCount - 1))
        ->map(fn (int $month) => Carbon::parse('2026-10-23')->addMonthsNoOverflow($month)->toDateString());

    $savings = [];
    foreach ($dates as $offset => $date) {
        $savings[$offset + 1] = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => 'pending',
            'amount' => '100.00',
            'archived' => false,
        ]);
    }

    return [$user, $piggyBank, $savings];
}

/**
 * Tick a saving with a custom amount, the way the "Mark as Saved" dialog records it.
 */
function forecastTick(PiggyBank $piggyBank, ScheduledSaving $saving, string $amount): void
{
    $saving->update(['status' => 'saved', 'saved_amount' => $amount]);
    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'scheduled_saving_id' => $saving->id,
        'type' => 'scheduled_add',
        'amount' => $amount,
    ]);
}

function forecastMoveMoney(PiggyBank $piggyBank, string $type, string $amount): void
{
    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'type' => $type,
        'amount' => $amount,
    ]);
}

function forecastHtml(User $user, PiggyBank $piggyBank, string $locale = 'en'): string
{
    $url = route("localized.piggy-banks.show.{$locale}", ['locale' => $locale, 'piggy_id' => $piggyBank->id]);

    return actingAs($user)->get($url)->assertOk()->getContent();
}

it('shows on track with the final saving date when the plan reaches the goal', function () {
    [$user, $piggyBank] = forecastPiggyBank();

    $html = forecastHtml($user, $piggyBank);

    expect($html)->toContain('data-forecast-state="on_track"')
        ->and($html)->toContain("you'll reach your goal on <strong>23 December 2026</strong>.");
});

it('shows behind after a partial saving, with both fixes', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], '70.00');

    $html = forecastHtml($user, $piggyBank);

    expect($html)->toContain('data-forecast-state="behind"')
        ->and($html)->toContain("you'll end up with <strong>€270.00</strong>.")
        ->and($html)->toContain("That's <strong>€30.00</strong> less than your goal.")
        ->and($html)->toMatch('/schedule-forecast-add-button[^>]*data-amount="30.00"/')
        ->and($html)->toContain('Put €30.00 in today')
        ->and($html)->toContain('schedule-forecast-spread-button')
        ->and($html)->toContain('€30.00 is added to 2 savings');
});

it('shows behind after a withdrawal', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], '100.00');
    forecastMoveMoney($piggyBank, 'manual_withdraw', '-40.00');

    expect(forecastHtml($user, $piggyBank))->toContain("That's <strong>€40.00</strong> less than your goal.");
});

it('shows ahead after a manual deposit, with Lower my savings as its only option (#1105)', function () {
    [$user, $piggyBank] = forecastPiggyBank();
    forecastMoveMoney($piggyBank, 'manual_add', '50.00');

    $html = forecastHtml($user, $piggyBank);

    expect($html)->toContain('data-forecast-state="ahead"')
        ->and($html)->toContain("you'll end up with <strong>€350.00</strong>. That's <strong>€50.00</strong> more than your goal.")
        ->and($html)->toContain('See options')
        ->and($html)->toContain('schedule-forecast-lower-button')
        ->and($html)->toContain('Lower my savings')
        ->and($html)->toContain('€50.00 comes off 3 savings')
        ->and($html)->toContain('\\/en\\/piggy-banks\\/'.$piggyBank->id.'\\/lower-savings')
        ->and($html)->not->toContain('schedule-forecast-add-button')
        ->and($html)->not->toContain('schedule-forecast-spread-button');
});

it('asks before lowering, with the surplus, the new amounts and the unchanged goal (#1105)', function () {
    [$user, $piggyBank] = forecastPiggyBank();
    forecastMoveMoney($piggyBank, 'manual_add', '50.00');

    $html = forecastHtml($user, $piggyBank);

    preg_match('/id="schedule-forecast-lower-amount"[^>]*>([^<]*)</', $html, $amount);

    expect($html)->toContain('Lower your savings to end at your goal?')
        ->and(trim($amount[1]))->toBe('€50.00')
        ->and($html)->toContain('id="schedule-forecast-lower-rows"')
        ->and($html)->toMatch('/3 savings go down by .{1,12}16\.00 or .{1,12}17\.00\./')
        ->and($html)->toContain('Your goal and your goal date stay the same.')
        ->and($html)->toContain('performLowerSavings(lowerUrl, '.$piggyBank->id.')');
});

it('names the one saving that goes down on the lowering option', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], '100.00');
    forecastTick($piggyBank, $savings[2], '100.00');
    forecastMoveMoney($piggyBank, 'manual_add', '40.00');

    expect(forecastHtml($user, $piggyBank))->toContain('1 saving goes down by €40.00')
        ->and(forecastHtml($user, $piggyBank))->not->toContain('comes off');
});

it('keeps the ahead strip a plain sentence when lowering is not offered', function (string $extra) {
    [$user, $piggyBank] = forecastPiggyBank();
    forecastMoveMoney($piggyBank, 'manual_add', $extra);

    $html = forecastHtml($user, $piggyBank);

    expect($html)->toContain('data-forecast-state="ahead"')
        ->and($html)->toContain('more than your goal.')
        ->and($html)->not->toContain('schedule-forecast-lower-button')
        ->and($html)->not->toContain('schedule-forecast-options')
        ->and($html)->not->toContain('lowerUrl');
})->with([
    'a saving would end under one unit' => ['299.00'],
    'the surplus is under one unit' => ['0.50'],
]);

it('writes the lowering option in French and Turkish', function (string $locale, string $label, string $detail, string $title) {
    [$user, $piggyBank] = forecastPiggyBank('active', $locale);
    forecastMoveMoney($piggyBank, 'manual_add', '50.00');

    $html = forecastHtml($user, $piggyBank, $locale);

    expect($html)->toContain($label)
        ->and($html)->toContain($detail)
        ->and($html)->toContain($title);
})->with([
    ['fr', 'Baisser mes versements', 'est retiré de 3 versements', 'Baisser vos versements pour finir à votre objectif ?'],
    ['tr', 'Birikimlerimi düşür', '3 birikimden düşülür', 'Birikimlerin hedefinde bitecek şekilde düşürülsün mü?'],
]);

it('keeps the forecast unchanged when a saving is skipped', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], '70.00');
    Carbon::setTestNow('2026-11-23 12:00:00');
    $service = app(ScheduleForecastService::class);
    $gapBefore = $service->gapMinor($piggyBank);

    app(ScheduledSavingSkipService::class)->skip($savings[2]);

    expect($service->gapMinor($piggyBank->fresh()))->toBe($gapBefore)
        ->and($gapBefore)->toBe(3000)
        ->and(forecastHtml($user, $piggyBank))->toContain("That's <strong>€30.00</strong> less than your goal.");
});

it('counts overdue pending savings as still to come', function () {
    [$user, $piggyBank] = forecastPiggyBank();
    Carbon::setTestNow('2026-11-30 12:00:00');

    expect(forecastHtml($user, $piggyBank))->toContain("you'll reach your goal on <strong>23 December 2026</strong>.");
});

it('turns late, naming the overdue savings and no date, once the final saving date has passed', function () {
    [$user, $piggyBank] = forecastPiggyBank();
    Carbon::setTestNow('2026-12-24 12:00:00');

    $html = forecastHtml($user, $piggyBank);

    expect($html)->toContain('data-forecast-state="late"')
        ->and($html)->toContain("Save your <strong>3 overdue savings</strong> and you'll reach your goal.")
        ->and($html)->not->toContain("you'll reach your goal on")
        ->and($html)->not->toContain('schedule-forecast-add-button');
});

it('stays on track with the date on the day of the final saving', function () {
    [$user, $piggyBank] = forecastPiggyBank();
    Carbon::setTestNow('2026-12-23 12:00:00');

    $html = forecastHtml($user, $piggyBank);

    expect($html)->toContain('data-forecast-state="on_track"')
        ->and($html)->toContain("you'll reach your goal on <strong>23 December 2026</strong>.");
});

it('names a single overdue saving without a count', function () {
    [$user, $piggyBank] = forecastPiggyBank(savingCount: 1);
    Carbon::setTestNow('2026-10-24 12:00:00');

    $html = forecastHtml($user, $piggyBank);

    expect($html)->toContain('data-forecast-state="late"')
        ->and($html)->toContain("Save your <strong>overdue saving</strong> and you'll reach your goal.");
});

it('stays late and counts down as overdue savings are saved in full', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    Carbon::setTestNow('2026-12-24 12:00:00');
    forecastTick($piggyBank, $savings[1], '100.00');

    $forecast = app(ScheduleForecastService::class)->forecast($piggyBank->fresh());

    expect($forecast['state'])->toBe(ScheduleForecastService::LATE)
        ->and($forecast['overdueCount'])->toBe(2)
        ->and(forecastHtml($user, $piggyBank))->toContain('Save your <strong>2 overdue savings</strong>');
});

it('keeps behind and ahead as they are when every saving is overdue', function (string $type, string $amount, string $state) {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], '100.00');
    forecastMoveMoney($piggyBank, $type, $amount);
    Carbon::setTestNow('2026-12-24 12:00:00');

    $forecast = app(ScheduleForecastService::class)->forecast($piggyBank->fresh());

    expect($forecast['state'])->toBe($state)
        ->and($forecast['overdueCount'])->toBe(0)
        ->and(forecastHtml($user, $piggyBank))->toContain('data-forecast-state="'.$state.'"');
})->with([
    'behind' => ['manual_withdraw', '-40.00', ScheduleForecastService::BEHIND],
    'ahead' => ['manual_add', '50.00', ScheduleForecastService::AHEAD],
]);

it('renders the late strip in French and Turkish', function (string $locale, string $expected) {
    [$user, $piggyBank] = forecastPiggyBank(language: $locale);
    Carbon::setTestNow('2026-12-24 12:00:00');

    expect(forecastHtml($user, $piggyBank, $locale))->toContain($expected);
})->with([
    'fr' => ['fr', 'Faites vos <strong>3 versements en retard</strong> et vous atteindrez votre objectif.'],
    'tr' => ['tr', '<strong>Gecikmiş 3 birikimini</strong> de tamamlarsan hedefine ulaşacaksın.'],
]);

it('turns late at the saver\'s midnight, not the server\'s', function (string $timezone, string $state) {
    [$user, $piggyBank] = forecastPiggyBank();
    $user->update(['timezone' => $timezone]);
    Carbon::setTestNow('2026-12-23 21:30:00');

    $forecast = app(ScheduleForecastService::class)->forecast($piggyBank->fresh());

    expect($forecast['state'])->toBe($state)
        ->and(forecastHtml($user, $piggyBank))->toContain('data-forecast-state="'.$state.'"');
})->with([
    'still the 23rd in UTC' => ['UTC', ScheduleForecastService::ON_TRACK],
    'already the 24th in Istanbul' => ['Europe/Istanbul', ScheduleForecastService::LATE],
]);

it('counts only pending savings as overdue, never skipped or archived ones', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 4,
        'saving_date' => '2027-01-23',
        'status' => 'pending',
        'amount' => '100.00',
        'archived' => true,
    ]);
    Carbon::setTestNow('2026-12-24 12:00:00');
    app(ScheduledSavingSkipService::class)->skip($savings[1], SkipChoice::LowerGoal);

    $forecast = app(ScheduleForecastService::class)->forecast($piggyBank->fresh());

    expect($forecast['state'])->toBe(ScheduleForecastService::LATE)
        ->and($forecast['overdueCount'])->toBe(2)
        ->and(forecastHtml($user, $piggyBank))->toContain('Save your <strong>2 overdue savings</strong>');
});

it('shows the late strip in the schedule partial that every tick reloads', function () {
    [$user, $piggyBank] = forecastPiggyBank();
    Carbon::setTestNow('2026-12-24 12:00:00');
    $url = route('localized.piggy-banks.schedule.en', ['locale' => 'en', 'piggy_id' => $piggyBank->id]);

    $html = actingAs($user)->get($url)->assertOk()->getContent();

    expect($html)->toContain('data-forecast-state="late"')
        ->and($html)->toContain('Save your <strong>3 overdue savings</strong>');
});

it('is behind for any shortfall above zero, because the piggy bank only turns done at zero', function (string $saved, string $expected) {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], $saved);

    expect(forecastHtml($user, $piggyBank))->toContain($expected);
})->with([
    '0.01 short' => ['99.99', "That's <strong>€0.01</strong> less than your goal."],
    '0.50 short' => ['99.50', "That's <strong>€0.50</strong> less than your goal."],
    '1.00 short' => ['99.00', "That's <strong>€1.00</strong> less than your goal."],
    'exact' => ['100.00', 'data-forecast-state="on_track"'],
    '0.50 over' => ['100.50', "That's <strong>€0.50</strong> more than your goal."],
]);

it('gives Add money now the amount and the hint the manual form shows', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], '70.00');

    $html = forecastHtml($user, $piggyBank);

    expect($html)->toMatch('/schedule-forecast-add-button[^>]*data-amount="30.00"[^>]*data-hint="We filled in the €30.00 your plan is missing."/')
        ->and($html)->toContain('id="manual-amount-hint"');
});

it('gives a whole-number amount for a currency without cents', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    $piggyBank->update(['currency' => 'XOF']);
    forecastTick($piggyBank, $savings[1], '70.00');

    expect(forecastHtml($user, $piggyBank))->toMatch('/schedule-forecast-add-button[^>]*data-amount="30"/');
});

it('offers only Add money now for a shortfall under one unit', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], '99.50');

    $html = forecastHtml($user, $piggyBank);

    expect($html)->toMatch('/schedule-forecast-add-button[^>]*data-amount="0.50"/')
        ->and($html)->not->toContain('schedule-forecast-spread-button');
});

it('counts only the savings a spread actually raises', function (string $saved, string $expected) {
    [$user, $piggyBank, $savings] = forecastPiggyBank(savingCount: 6);
    forecastTick($piggyBank, $savings[1], $saved);

    expect(forecastHtml($user, $piggyBank))->toContain($expected);
})->with([
    '2.00 over 5 raises 2' => ['98.00', '€2.00 is added to 2 savings'],
    '2.50 over 5 raises 3' => ['97.50', '€2.50 is added to 3 savings'],
    '1.00 over 5 raises 1' => ['99.00', '1 saving goes up by €1.00'],
]);

it('hides Spread when no saving is left that is not yet due', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], '70.00');
    Carbon::setTestNow('2026-12-24 12:00:00');

    $html = forecastHtml($user, $piggyBank);

    expect($html)->toContain("That's <strong>€30.00</strong> less than your goal.")
        ->and($html)->toContain('schedule-forecast-add-button')
        ->and($html)->not->toContain('schedule-forecast-spread-button');
});

it('names the total, never a rounded share, when the shares differ', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], '69.00');

    $html = forecastHtml($user, $piggyBank);

    expect($html)->toContain('€31.00 is added to 2 savings')
        ->and($html)->not->toContain('go up by about');
});

it('shows nothing on a paused, done or cancelled piggy bank', function (string $status) {
    [$user, $piggyBank, $savings] = forecastPiggyBank($status);
    forecastTick($piggyBank, $savings[1], '70.00');

    expect(forecastHtml($user, $piggyBank))->not->toContain('id="schedule-forecast"');
})->with(['paused', 'done', 'cancelled']);

it('gives no forecast for a classic piggy bank', function () {
    $piggyBank = PiggyBank::factory()->classic()->create();

    expect(app(ScheduleForecastService::class)->forecast($piggyBank))->toBeNull();
});

it('no longer shows the old shortfall box once every saving is done', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    foreach ($savings as $saving) {
        forecastTick($piggyBank, $saving, '90.00');
    }

    $html = forecastHtml($user, $piggyBank);

    expect($html)->not->toContain('All scheduled savings completed!')
        ->and($html)->toContain("That's <strong>€30.00</strong> less than your goal.")
        ->and($html)->not->toContain('schedule-forecast-spread-button');
});

it('renders the forecast in French and Turkish', function (string $locale, string $expected) {
    [$user, $piggyBank, $savings] = forecastPiggyBank(language: $locale);
    forecastTick($piggyBank, $savings[1], '70.00');

    expect(forecastHtml($user, $piggyBank, $locale))->toContain($expected);
})->with([
    'fr' => ['fr', 'C’est <strong>'],
    'tr' => ['tr', 'Bu, hedefinden <strong>'],
]);

function forecastSpread(User $user, PiggyBank $piggyBank): TestResponse
{
    $url = route('localized.piggy-banks.spread-shortfall.en', ['locale' => 'en', 'piggy_id' => $piggyBank->id]);

    return actingAs($user)->postJson($url);
}

/**
 * @param  array<int, ScheduledSaving>  $savings
 * @return array<int, string> Fresh amounts keyed by saving number
 */
function forecastAmounts(array $savings): array
{
    return collect($savings)->map(fn (ScheduledSaving $saving) => (string) $saving->fresh()->amount)->all();
}

it('spreads the shortfall over the savings not yet due and reads on track afterwards', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], '70.00');

    forecastSpread($user, $piggyBank)->assertOk()->assertJson([
        'message' => __('forecast_spread_done'),
        'increases' => [
            $savings[2]->id => MoneyFormatHelper::format(15, 'EUR'),
            $savings[3]->id => MoneyFormatHelper::format(15, 'EUR'),
        ],
    ]);

    expect(forecastAmounts($savings))->toBe([1 => '100.00', 2 => '115.00', 3 => '115.00'])
        ->and($piggyBank->fresh()->balance)->toEqual(70.0)
        ->and($piggyBank->transactions()->count())->toBe(1)
        ->and(forecastHtml($user, $piggyBank))->toContain('data-forecast-state="on_track"');
});

it('spreads by the skip rule: whole units first, cents on the final saving', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank(savingCount: 6);
    forecastTick($piggyBank, $savings[1], '97.50');

    $increases = forecastSpread($user, $piggyBank)->assertOk()->json('increases');

    // Savings 4 and 5 gain nothing, so the page draws no "+" line on them (#1034)
    expect($increases)->toBe([
        (string) $savings[2]->id => MoneyFormatHelper::format(1, 'EUR'),
        (string) $savings[3]->id => MoneyFormatHelper::format(1, 'EUR'),
        (string) $savings[6]->id => MoneyFormatHelper::format(0.5, 'EUR'),
    ]);

    expect(forecastAmounts($savings))->toBe([
        1 => '100.00',
        2 => '101.00',
        3 => '101.00',
        4 => '100.00',
        5 => '100.00',
        6 => '100.50',
    ]);
});

it('describes the spread in the dialog as the Skip dialog does, with the amount under the question', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank(savingCount: 6);
    forecastTick($piggyBank, $savings[1], '69.00');

    $html = forecastHtml($user, $piggyBank);
    // The suite's own locale is Turkish; the page above was rendered in English
    app()->setLocale('en');
    $detail = app(ScheduleForecastService::class)->forecast($piggyBank->fresh())['spreadDetail'];
    preg_match('/id="schedule-forecast-spread-amount"[^>]*>([^<]*)</', $html, $amount);

    expect($detail['sentence'])->toBe('5 savings go up by €6.00 or €7.00.')
        ->and($detail['show'])->toBe('See the new amounts')
        ->and($detail['from'])->toBe('From '.$savings[2]->saving_date->translatedFormat('j F Y'))
        ->and($detail['groups'])->toBe([
            ['label' => '1 saving', 'now' => '€100.00', 'new' => '€107.00'],
            ['label' => '4 savings', 'now' => '€100.00', 'new' => '€106.00'],
        ])
        ->and($detail['more'])->toBeNull()
        ->and($amount[1])->toBe('€31.00')
        ->and($html)->toContain('spreadAmounts: JSON.parse(')
        ->and($html)->toContain('x-text="spreadAmounts.sentence"')
        ->and($html)->toContain('Your goal and your goal date stay the same.')
        ->and($html)->not->toContain('Missing amount');
});

it('gives no spread detail when Spread is not offered', function () {
    [, $piggyBank] = forecastPiggyBank(savingCount: 6);

    expect(app(ScheduleForecastService::class)->forecast($piggyBank->fresh())['spreadDetail'])->toBeNull();
});

it('refuses to spread when there is nothing to spread', function (string $saved, string $status, string $now, string $message) {
    [$user, $piggyBank, $savings] = forecastPiggyBank($status);
    forecastTick($piggyBank, $savings[1], $saved);
    Carbon::setTestNow($now);
    $amountsBefore = forecastAmounts($savings);

    forecastSpread($user, $piggyBank)->assertUnprocessable()->assertJson(['error' => __($message)]);

    expect(forecastAmounts($savings))->toBe($amountsBefore);
})->with([
    'on track' => ['100.00', 'active', '2026-10-08 12:00:00', 'forecast_spread_not_needed'],
    'under one unit' => ['99.50', 'active', '2026-10-08 12:00:00', 'forecast_spread_not_needed'],
    'paused' => ['70.00', 'paused', '2026-10-08 12:00:00', 'forecast_spread_not_available'],
    'nothing not yet due' => ['70.00', 'active', '2026-12-24 12:00:00', 'skip_saving_nothing_to_spread'],
]);

it('refuses a second spread of the same shortfall', function () {
    [$user, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], '70.00');

    forecastSpread($user, $piggyBank)->assertOk();
    forecastSpread($user, $piggyBank)->assertUnprocessable();

    expect(forecastAmounts($savings))->toBe([1 => '100.00', 2 => '115.00', 3 => '115.00']);
});

it('forbids spreading on another user\'s piggy bank', function () {
    [, $piggyBank, $savings] = forecastPiggyBank();
    forecastTick($piggyBank, $savings[1], '70.00');

    forecastSpread(User::factory()->create(), $piggyBank)->assertForbidden();

    expect(forecastAmounts($savings))->toBe([1 => '100.00', 2 => '100.00', 3 => '100.00']);
});

it('carries the lowering in words and rows when the plan is ahead (#1105)', function () {
    app()->setLocale('en');
    [, $piggyBank] = forecastPiggyBank();
    forecastMoveMoney($piggyBank, 'manual_add', '50.00');

    $forecast = app(ScheduleForecastService::class)->forecast($piggyBank);

    expect($forecast['state'])->toBe(ScheduleForecastService::AHEAD)
        ->and($forecast['lowerDetail'])->toBe([
            'sentence' => '3 savings go down by €16.00 or €17.00.',
            'show' => 'See the new amounts',
            'hide' => 'Hide the new amounts',
            'from' => 'From 23 October 2026',
            'groups' => [
                ['label' => '2 savings', 'now' => '€100.00', 'new' => '€83.00'],
                ['label' => '1 saving', 'now' => '€100.00', 'new' => '€84.00'],
            ],
            'more' => null,
            'count' => 3,
        ])
        ->and($forecast['spreadDetail'])->toBeNull();
});

it('counts overdue savings in the lowering, which a spread leaves out', function () {
    app()->setLocale('en');
    [, $piggyBank] = forecastPiggyBank();
    forecastMoveMoney($piggyBank, 'manual_add', '60.00');

    // The first saving, due 23 October, is overdue
    Carbon::setTestNow('2026-11-01 12:00:00');

    $forecast = app(ScheduleForecastService::class)->forecast($piggyBank);

    expect($forecast['lowerDetail']['sentence'])->toBe('3 savings go down by €20.00.')
        ->and($forecast['lowerDetail']['from'])->toBe('From 23 October 2026');
});

it('carries no lowering when it would leave a saving under one unit', function () {
    [, $piggyBank] = forecastPiggyBank();
    forecastMoveMoney($piggyBank, 'manual_add', '299.00');

    $forecast = app(ScheduleForecastService::class)->forecast($piggyBank);

    expect($forecast['state'])->toBe(ScheduleForecastService::AHEAD)
        ->and($forecast['lowerDetail'])->toBeNull();
});

it('carries no lowering when the surplus is under one unit', function () {
    [, $piggyBank] = forecastPiggyBank();
    forecastMoveMoney($piggyBank, 'manual_add', '0.50');

    $forecast = app(ScheduleForecastService::class)->forecast($piggyBank);

    expect($forecast['state'])->toBe(ScheduleForecastService::AHEAD)
        ->and($forecast['lowerDetail'])->toBeNull();
});

it('carries no lowering when the plan is on track or behind', function () {
    [, $piggyBank, $savings] = forecastPiggyBank();

    expect(app(ScheduleForecastService::class)->forecast($piggyBank)['lowerDetail'])->toBeNull();

    forecastTick($piggyBank, $savings[1], '70.00');

    expect(app(ScheduleForecastService::class)->forecast($piggyBank->fresh())['lowerDetail'])->toBeNull();
});

<?php

use Brick\Money\Money;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * The saving day picker inside the weekly and monthly step 3 cards (#233). The cards and
 * the picker are built in JavaScript (resources/js/saving-day-picker.js), so the page is
 * checked for what it hands the script, and the sources are checked for their strings,
 * because window.Laravel.translations has no fallback.
 */
function savingDayStep3Page(string $strategy, string $locale = 'en', array $step3 = []): TestResponse
{
    $step3Key = $strategy === 'pick-date' ? 'pick_date_step3' : 'enter_saving_amount_step3';

    return test()
        ->withSession([
            'currency' => 'EUR',
            'chosen_strategy' => $strategy,
            'pick_date_step1' => [
                'name' => 'Picker',
                'currency' => 'EUR',
                'price' => Money::of(1200, 'EUR'),
                'starting_amount' => null,
                'preview' => [],
            ],
            ...($step3 ? [$step3Key => $step3] : []),
        ])
        ->get(localizedRoute("localized.create-piggy-bank.{$strategy}.step-3", [], $locale));
}

it('hands the script no chosen day when there is none', function (string $strategy) {
    savingDayStep3Page($strategy)->assertOk()
        ->assertSee('savingDay: {"weekday":null,"day_of_month":null}', false)
        ->assertDontSee('Choose your saving day');
})->with(['pick-date', 'enter-saving-amount']);

it('hands the script the chosen day from the step 3 data, for Previous and a resumed draft', function () {
    savingDayStep3Page('pick-date', 'en', ['date' => '2027-03-20', 'calculations' => [], 'weekday' => 3, 'day_of_month' => 25])
        ->assertOk()
        ->assertSee('savingDay: {"weekday":3,"day_of_month":25}', false);

    savingDayStep3Page('enter-saving-amount', 'en', [
        'saving_amount' => Money::of(100, 'EUR'),
        'selected_frequency' => 'months',
        'target_dates' => [],
        'weekday' => 5,
        'day_of_month' => null,
    ])
        ->assertOk()
        ->assertSee('savingDay: {"weekday":5,"day_of_month":null}', false)
        ->assertSee('name="weekday" id="savingWeekdayInput"', false)
        ->assertSee('name="day_of_month" id="savingDayOfMonthInput"', false);
});

it('hands the script the weekday names in the page language, keyed by ISO weekday', function () {
    savingDayStep3Page('pick-date', 'en')
        ->assertSee('weekdayNames: {"1":"Monday","2":"Tuesday","3":"Wednesday","4":"Thursday","5":"Friday","6":"Saturday","7":"Sunday"}', false);

    savingDayStep3Page('pick-date', 'tr')->assertOk()->assertSee('"1":"Pazartesi"', false);
    savingDayStep3Page('pick-date', 'fr')->assertOk()->assertSee('"1":"lundi"', false);
});

it('has every saving day string in every locale', function () {
    $sources = file_get_contents(resource_path('js/saving-day-picker.js'))
        .file_get_contents(resource_path('js/pick-date-strategy-frequency-options.js'))
        .file_get_contents(resource_path('js/enter-saving-amount-strategy.js'));

    // Every quoted key in the sources, less the element id the weekly picker shares the prefix with
    preg_match_all("/'(saving_day_[a-z_]+|first_saving_label|final_saving_label|day_31_option)'/", $sources, $matches);
    $keys = array_diff(array_unique($matches[1]), ['saving_day_of_month']);

    expect($keys)->toContain(
        'first_saving_label',
        'final_saving_label',
        'saving_day_weekly_picker_label',
        'saving_day_two_weeks_picker_label',
        'saving_day_monthly_picker_label',
        'saving_day_picker_hint',
        'saving_day_no_preference',
        'saving_day_dropped_weekly',
        'saving_day_dropped_monthly',
        'day_31_option',
    );

    foreach (['en', 'fr', 'tr'] as $locale) {
        $translations = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

        foreach ($keys as $key) {
            expect($translations)->toHaveKey($key);
        }
    }
});

it('labels day 31 of the monthly picker as the last day of the month (#826)', function () {
    $picker = file_get_contents(resource_path('js/saving-day-picker.js'));

    expect($picker)->toContain("index === 30 ? t['day_31_option'] : String(index + 1)");

    foreach (['en' => '31 (last day of the month)', 'fr' => '31 (dernier jour du mois)', 'tr' => '31 (ayın son günü)'] as $locale => $label) {
        savingDayStep3Page('pick-date', $locale)->assertOk()->assertSee('"day_31_option":'.json_encode($label), false);
        savingDayStep3Page('enter-saving-amount', $locale)->assertOk()->assertSee('"day_31_option":'.json_encode($label), false);
    }
});

it('keeps both choices in one state and opens the picker only on the checked card', function () {
    $picker = file_get_contents(resource_path('js/saving-day-picker.js'));

    expect($picker)->toContain('window.Laravel.savingDay')
        ->and($picker)->toContain('Intl.DateTimeFormat().resolvedOptions().timeZone')
        ->and($picker)->toContain("const PERIOD_FIELDS = {weeks: 'weekday', two_weeks: 'weekday', months: 'day_of_month'}")
        ->and($picker)->toContain('picker.dataset.period !== checked');
});

it('sends the chosen day with both calculations and keeps only the newest reply', function (string $file) {
    $js = file_get_contents(resource_path("js/{$file}"));

    expect($js)->toContain("from './saving-day-picker.js'")
        ->and($js)->toContain('savingDayPayload(savingDayState)')
        ->and($js)->toContain('savingDayPickerHtml(')
        ->and($js)->toContain('onSavingDayChange(savingDayState')
        ->and($js)->toContain('calculation !== latestCalculation');
})->with([
    'pick-date' => ['pick-date-strategy-frequency-options.js'],
    'enter-amount' => ['enter-saving-amount-strategy.js'],
]);

it('removes a chosen day that leaves its card no plan, recalculates and says so', function () {
    $js = file_get_contents(resource_path('js/pick-date-strategy-frequency-options.js'));
    $picker = file_get_contents(resource_path('js/saving-day-picker.js'));

    expect($js)->toContain('const dropped = dropSavingDaysWithoutPlan(data, savingDayState);')
        ->and($js)->toContain('savingDayNotices.push(...dropped);')
        ->and($picker)->toContain('.some(type => data[type]?.amount && data[type].frequency > 1)')
        ->and($picker)->toContain("state[field] = '';");
});

it('reaches no plan for the chosen day exactly when the server counts none or one', function () {
    // The case the page drops: 25 October target, monthly on the 26th from Saturday 10 October
    Carbon::setTestNow(Carbon::parse('2026-10-10 12:00:00', 'UTC'));

    $json = test()
        ->withSession(['pick_date_step1' => ['price' => Money::of(1200, 'EUR'), 'starting_amount' => null]])
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => '2026-10-25', 'day_of_month' => 26])
        ->assertOk()
        ->json();

    Carbon::setTestNow();

    expect($json['months']['amount'])->toBeNull()
        ->and($json['months']['frequency'])->toBe(0);
});

it('hands the script a hint naming the first saving date from step 1', function (string $strategy) {
    Carbon::setTestNow(Carbon::parse('2026-10-08 12:00:00', 'UTC'));

    test()
        ->withSession([
            'currency' => 'EUR',
            'chosen_strategy' => $strategy,
            'pick_date_step1' => [
                'name' => 'Picker',
                'currency' => 'EUR',
                'price' => Money::of(1200, 'EUR'),
                'starting_amount' => null,
                'preview' => [],
                'start_date' => '2027-03-01',
            ],
        ])
        ->get(localizedRoute("localized.create-piggy-bank.{$strategy}.step-3", [], 'en'))
        ->assertOk()
        ->assertSee('savingDayHint: "Optional. With no preference, your first saving is on Mon, Mar 1, 2027."', false);

    Carbon::setTestNow();
})->with(['pick-date', 'enter-saving-amount']);

it('renders the hint the page hands it before the generic one', function () {
    expect(file_get_contents(resource_path('js/saving-day-picker.js')))
        ->toContain("window.Laravel.savingDayHint || t['saving_day_picker_hint']");
});

it('gives the every-two-weeks card its own weekday picker on the shared weekday (#1092)', function () {
    $picker = file_get_contents(resource_path('js/saving-day-picker.js'));

    // Two weekday selects are on the page at once, so each needs its own id
    expect($picker)->toContain("two_weeks: 'saving_weekday_two_weeks'")
        ->and($picker)->toContain("two_weeks: t['saving_day_two_weeks_picker_label']");

    foreach (['en' => 'Save every 2 weeks on', 'fr' => 'Épargner toutes les 2 semaines le', 'tr' => '2 haftada bir şu gün'] as $locale => $label) {
        $translations = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

        expect($translations['saving_day_two_weeks_picker_label'])->toBe($label);
    }
});

it('drops a chosen weekday only when neither card that uses it has a plan (#1092)', function () {
    $picker = file_get_contents(resource_path('js/saving-day-picker.js'));

    expect($picker)->toContain('[...new Set(Object.values(PERIOD_FIELDS))].forEach(field => {')
        ->and($picker)->toContain('.filter(type => PERIOD_FIELDS[type] === field)')
        ->and($picker)->toContain('.some(type => data[type]?.amount && data[type].frequency > 1)');
});

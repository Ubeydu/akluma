<?php

use App\Enums\ReplanMode;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ScheduleContinuationService;
use App\Services\ScheduleRecalculationService;
use Carbon\Carbon;

/**
 * Where the unpaid savings of an every-two-weeks plan go after a recalculation or a resume
 * (#1092). A two-week period is a pair of ISO weeks counted from the week of the latest
 * pending saving, so the new savings stay 14 days apart on the plan's own alternate weeks
 * and a period that holds a saved or skipped saving never gets a second one.
 *
 * Unless a test says otherwise the clock is frozen on Friday 20 November 2026 at noon UTC,
 * the saver is on UTC, and the plan was created with savings on Tuesday 17 November,
 * 1 December, 15 December and 29 December.
 *
 * @param  array<string, string|array{0: string, 1: bool}>  $savings  Date => status, or [status, skip_reminder]
 */
function twoWeekPiggyBank(array $savings): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => User::factory()->create(['timezone' => 'UTC'])->id,
        'status' => 'active',
        'currency' => 'EUR',
        'selected_frequency' => 'two_weeks',
        'starting_amount' => 0,
        'final_total' => 100 * count($savings),
    ]);

    $number = 1;

    foreach ($savings as $date => $state) {
        [$status, $skipReminder] = is_array($state) ? $state : [$state, false];

        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $number++,
            'amount' => 100,
            'saving_date' => $date,
            'status' => $status,
            'skip_reminder' => $skipReminder,
        ]);
    }

    return $piggyBank;
}

/**
 * @return array<int, string>
 */
function twoWeekContinuationDates(PiggyBank $piggyBank, int $count): array
{
    return array_map(
        fn (Carbon $date) => $date->toDateString(),
        app(ScheduleContinuationService::class)->dates($piggyBank, $count)
    );
}

/**
 * @param  array<int, string>  $dates
 * @return array<int, int>
 */
function gapsInDays(array $dates): array
{
    $gaps = [];

    for ($index = 1; $index < count($dates); $index++) {
        $gaps[] = (int) Carbon::parse($dates[$index - 1])->diffInDays(Carbon::parse($dates[$index]));
    }

    return $gaps;
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-20 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('continues after two savings ticked ahead without filling the weeks between', function () {
    $piggyBank = twoWeekPiggyBank([
        '2026-11-17' => 'saved',
        '2026-12-01' => 'saved',
        '2026-12-15' => 'pending',
        '2026-12-29' => 'pending',
    ]);

    $dates = twoWeekContinuationDates($piggyBank, 3);

    expect($dates)->toBe(['2026-12-15', '2026-12-29', '2027-01-12'])
        ->and(gapsInDays($dates))->toBe([14, 14]);
});

it('skips the period of a saving ticked ahead when the first saving is overdue', function (string $paidStatus) {
    $piggyBank = twoWeekPiggyBank([
        '2026-11-17' => 'pending',
        '2026-12-01' => $paidStatus,
        '2026-12-15' => 'pending',
        '2026-12-29' => 'pending',
    ]);

    $dates = twoWeekContinuationDates($piggyBank, 3);

    expect($dates)->toBe(['2026-12-15', '2026-12-29', '2027-01-12'])
        ->and(gapsInDays($dates))->toBe([14, 14]);
})->with(['saved', 'skipped']);

it('moves an overdue plan to its next own week, not to next week', function () {
    $piggyBank = twoWeekPiggyBank([
        '2026-11-17' => 'pending',
        '2026-12-01' => 'pending',
        '2026-12-15' => 'pending',
        '2026-12-29' => 'pending',
    ]);

    expect(twoWeekContinuationDates($piggyBank, 4))
        ->toBe(['2026-12-01', '2026-12-15', '2026-12-29', '2027-01-12']);
});

it('resumes after a pause of five weeks on the plan\'s weekday and weeks', function () {
    $piggyBank = twoWeekPiggyBank([
        '2026-11-17' => 'pending',
        '2026-12-01' => 'pending',
        '2026-12-15' => 'pending',
        '2026-12-29' => 'pending',
    ]);

    Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00', 'UTC'));

    $dates = twoWeekContinuationDates($piggyBank, 4);

    expect($dates)->toBe(['2026-12-29', '2027-01-12', '2027-01-26', '2027-02-09'])
        ->and(gapsInDays($dates))->toBe([14, 14, 14]);
});

it('keeps a first saving date that is still ahead', function () {
    $piggyBank = twoWeekPiggyBank([
        '2026-12-01' => 'pending',
        '2026-12-15' => 'pending',
        '2026-12-29' => 'pending',
    ]);

    expect(twoWeekContinuationDates($piggyBank, 3))->toBe(['2026-12-01', '2026-12-15', '2026-12-29']);
});

it('keeps a first saving dated today that has no reminder', function () {
    $piggyBank = twoWeekPiggyBank([
        '2026-11-20' => ['pending', true],
        '2026-12-04' => 'pending',
        '2026-12-18' => 'pending',
    ]);

    expect(twoWeekContinuationDates($piggyBank, 3))->toBe(['2026-11-20', '2026-12-04', '2026-12-18']);
});

it('follows the new weekday after a reminder-day change left the current saving on the old one', function () {
    $piggyBank = twoWeekPiggyBank([
        '2026-11-17' => 'pending',
        '2026-11-30' => 'pending',
        '2026-12-14' => 'pending',
        '2026-12-28' => 'pending',
    ]);

    $dates = twoWeekContinuationDates($piggyBank, 4);

    expect($dates)->toBe(['2026-11-30', '2026-12-14', '2026-12-28', '2027-01-11'])
        ->and(gapsInDays($dates))->toBe([14, 14, 14]);
});

it('blocks a period whose saving was saved on the old weekday', function () {
    $piggyBank = twoWeekPiggyBank([
        '2026-12-01' => 'saved',
        '2026-11-16' => 'pending',
        '2026-12-14' => 'pending',
    ]);

    expect(twoWeekContinuationDates($piggyBank, 2))->toBe(['2026-12-14', '2026-12-28']);
});

it('recalculates into savings 14 days apart, clear of the ticked ones', function () {
    $piggyBank = twoWeekPiggyBank([
        '2026-11-17' => 'saved',
        '2026-12-01' => 'saved',
        '2026-12-15' => 'pending',
        '2026-12-29' => 'pending',
    ]);

    twoWeekReplan($piggyBank, 40);

    $pending = $piggyBank->scheduledSavings()->where('status', 'pending')->where('archived', false)
        ->orderBy('saving_date')->pluck('saving_date')
        ->map(fn ($date) => Carbon::parse($date)->toDateString())
        ->all();

    expect(count($pending))->toBeGreaterThan(2)
        ->and($pending[0])->toBe('2026-12-15')
        ->and(array_unique(gapsInDays($pending)))->toBe([14])
        ->and(array_unique(array_map(fn (string $date) => Carbon::parse($date)->isoWeekday(), $pending)))->toBe([2]);
});

/**
 * Change the amount per saving the way "Change Your Plan" does (#573): the plan is worked
 * out first, then stored with its fingerprint.
 */
function twoWeekReplan(PiggyBank $piggyBank, int $amount): void
{
    $service = app(ScheduleRecalculationService::class);

    $service->apply($piggyBank, ReplanMode::Amount, (string) $amount, $service->plan($piggyBank, ReplanMode::Amount, (string) $amount)->fingerprint());
}

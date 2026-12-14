<?php

use App\Enums\ReplanMode;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ScheduleContinuationService;
use App\Services\ScheduleRecalculationService;
use Carbon\Carbon;

/**
 * A recalculation never places a saving before the earliest pending one (#887), so a plan
 * whose first saving date is still ahead keeps it, while running and overdue plans
 * recalculate as before. The clock is frozen on Thursday 22 October 2026 at noon UTC, and
 * the saver is on UTC.
 */
function recalculationFloorPiggyBank(string $frequency, array $pendingDates): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => User::factory()->create(['timezone' => 'UTC'])->id,
        'status' => 'active',
        'currency' => 'EUR',
        'selected_frequency' => $frequency,
        'starting_amount' => 0,
        'final_total' => 100 * count($pendingDates),
    ]);

    foreach ($pendingDates as $index => $date) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $index + 1,
            'amount' => 100,
            'saving_date' => $date,
        ]);
    }

    return $piggyBank;
}

/**
 * @return array<int, string>
 */
function continuationDates(PiggyBank $piggyBank, int $count): array
{
    return array_map(
        fn (Carbon $date) => $date->toDateString(),
        app(ScheduleContinuationService::class)->dates($piggyBank, $count)
    );
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-22 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('keeps a future first saving date', function (string $frequency, array $pendingDates, array $expected) {
    $piggyBank = recalculationFloorPiggyBank($frequency, $pendingDates);

    expect(continuationDates($piggyBank, count($expected)))->toBe($expected);
})->with([
    'monthly from 1 March' => ['months', ['2027-03-01', '2027-04-01', '2027-05-01'], ['2027-03-01', '2027-04-01', '2027-05-01']],
    'weekly from Friday 6 November' => ['weeks', ['2026-11-06', '2026-11-13'], ['2026-11-06', '2026-11-13']],
    'daily from 1 December' => ['days', ['2026-12-01', '2026-12-02'], ['2026-12-01', '2026-12-02']],
    'monthly on the 31st from 30 November' => ['months', ['2026-11-30', '2026-12-31'], ['2026-11-30', '2026-12-31']],
]);

it('recalculates a running or overdue plan exactly as before', function (string $frequency, array $pendingDates, array $expected) {
    $piggyBank = recalculationFloorPiggyBank($frequency, $pendingDates);

    expect(continuationDates($piggyBank, count($expected)))->toBe($expected);
})->with([
    'monthly, next saving within a month' => ['months', ['2026-11-15', '2026-12-15'], ['2026-11-15', '2026-12-15']],
    'weekly, next saving within a week' => ['weeks', ['2026-10-23', '2026-10-30'], ['2026-10-23', '2026-10-30']],
    'daily, next saving tomorrow' => ['days', ['2026-10-23', '2026-10-24'], ['2026-10-23', '2026-10-24']],
    'monthly, overdue' => ['months', ['2026-10-01', '2026-11-01'], ['2026-11-01', '2026-12-01']],
    'daily, overdue' => ['days', ['2026-10-20', '2026-10-21'], ['2026-10-23', '2026-10-24']],
]);

it('keeps a future first saving date when the saving amount changes', function () {
    $piggyBank = recalculationFloorPiggyBank('months', ['2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01']);

    recalculationFloorReplan($piggyBank, 200);

    $pending = $piggyBank->scheduledSavings()->where('status', 'pending')->where('archived', false)
        ->orderBy('saving_date')->pluck('saving_date')
        ->map(fn ($date) => Carbon::parse($date)->toDateString())
        ->all();

    expect($pending)->toBe(['2027-03-01', '2027-04-01']);
});

/**
 * Change the amount per saving the way "Change Your Plan" does (#573): the plan is worked
 * out first, then stored with its fingerprint.
 */
function recalculationFloorReplan(PiggyBank $piggyBank, int $amount): void
{
    $service = app(ScheduleRecalculationService::class);

    $service->apply($piggyBank, ReplanMode::Amount, (string) $amount, $service->plan($piggyBank, ReplanMode::Amount, (string) $amount)->fingerprint());
}

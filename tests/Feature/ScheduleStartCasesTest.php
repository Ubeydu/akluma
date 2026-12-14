<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/**
 * Guards #635: a recalculation and a resume put the unpaid savings on the saver's own day,
 * strictly after the saver's local today, and skip every period that already holds a saved
 * or skipped saving.
 *
 * Each test is one of the plan's cases V635-01 to V635-15. The rows a case starts from are
 * the ones the creation wizard wrote when the case was built through the app on 2026-10-16;
 * everything after creation goes through the real endpoints.
 *
 * The test clock runs on UTC (phpunit.xml), so a bare test date is midnight UTC, 03:00 in
 * Istanbul, and the savers default to Istanbul to share its calendar date, as the accounts
 * the cases were built on did with the local clock.
 */
afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A scheduled Enter Periodic Saving Amount piggy bank of €100 savings, numbered in date order.
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @param  array<int, string>  $dates
 * @return array{0: User, 1: PiggyBank}
 */
function scheduleStartCase(
    string $now,
    string $frequency,
    array $dates,
    ?int $dayOfMonth = null,
    ?int $weekday = null,
    string $timezone = 'Europe/Istanbul'
): array {
    Carbon::setTestNow($now);

    $user = User::factory()->create(['timezone' => $timezone]);
    $goal = 100 * count($dates);

    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $user->id,
        'type' => 'scheduled',
        'status' => 'active',
        'currency' => 'EUR',
        'chosen_strategy' => 'enter-saving-amount',
        'selected_frequency' => $frequency,
        'price' => $goal,
        'starting_amount' => 0,
        'final_total' => $goal,
        'uptodate_final_total' => null,
        'reminder_day_of_month' => $dayOfMonth,
        'reminder_weekday' => $weekday,
    ]);

    foreach (array_values($dates) as $offset => $date) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => ScheduledSaving::STATUS_PENDING,
            'amount' => 100.00,
            'archived' => false,
            'recalculation_version' => 1,
        ]);
    }

    return [$user, $piggyBank];
}

/**
 * @param  array<int, int>  $numbers
 */
function scheduleStartTick(User $user, PiggyBank $piggyBank, array $numbers): void
{
    foreach ($numbers as $number) {
        $saving = $piggyBank->scheduledSavings()->where('saving_number', $number)->firstOrFail();

        actingAs($user)
            ->patchJson("/en/scheduled-savings/{$saving->id}", [
                'piggy_bank_id' => $piggyBank->id,
                'status' => ScheduledSaving::STATUS_SAVED,
                'amount' => 100,
            ])
            ->assertOk();
    }
}

/**
 * Recalculates and returns the dates of the savings it created, in saving_number order.
 *
 * @return array<int, string>
 */
function scheduleStartRecalculate(User $user, PiggyBank $piggyBank, int $newPeriodicAmount): array
{
    $highestNumber = $piggyBank->scheduledSavings()->max('saving_number');

    // "Change Your Plan" (#573): the preview, then the write with the preview's fingerprint
    $body = ['mode' => 'amount', 'value' => (string) $newPeriodicAmount];
    $body['fingerprint'] = actingAs($user)->postJson("/en/piggy-banks/{$piggyBank->id}/replan/preview", $body)->assertOk()->json('fingerprint');

    actingAs($user)
        ->postJson("/en/piggy-banks/{$piggyBank->id}/replan", $body)
        ->assertOk();

    return $piggyBank->scheduledSavings()
        ->active()
        ->where('saving_number', '>', $highestNumber)
        ->orderBy('saving_number')
        ->get()
        ->map(fn (ScheduledSaving $saving) => $saving->saving_date->toDateString())
        ->all();
}

function scheduleStartPause(User $user, PiggyBank $piggyBank): void
{
    actingAs($user)->patch("/en/piggy-banks/{$piggyBank->id}/pause")->assertOk();
}

/**
 * Resumes and returns the active pending savings, saving_number => date.
 *
 * @return array<int, string>
 */
function scheduleStartResume(User $user, PiggyBank $piggyBank, string $now): array
{
    Carbon::setTestNow($now);

    actingAs($user)->patch("/en/piggy-banks/{$piggyBank->id}/resume")->assertOk();

    return $piggyBank->scheduledSavings()
        ->active()
        ->where('status', ScheduledSaving::STATUS_PENDING)
        ->orderBy('saving_number')
        ->get()
        ->mapWithKeys(fn (ScheduledSaving $saving) => [$saving->saving_number => $saving->saving_date->toDateString()])
        ->all();
}

/**
 * The 16th of each month from October 2026 to March 2027: a monthly plan created on 15 October
 * with No preference.
 *
 * @return array<int, string>
 */
function scheduleStartSixteenths(): array
{
    return ['2026-10-16', '2026-11-16', '2026-12-16', '2027-01-16', '2027-02-16', '2027-03-16'];
}

it('V635-01 in order: skips the months already paid and leaves the reminder day alone', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'months', scheduleStartSixteenths());
    scheduleStartTick($user, $piggyBank, [1, 2]);

    expect(scheduleStartRecalculate($user, $piggyBank, 200))->toBe(['2026-12-16', '2027-01-16'])
        ->and($piggyBank->fresh()->reminder_day_of_month)->toBeNull();
});

it('V635-02 out of order: uses an open month behind a paid one', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'months', scheduleStartSixteenths());
    scheduleStartTick($user, $piggyBank, [2]);

    expect(scheduleStartRecalculate($user, $piggyBank, 200))->toBe(['2026-10-16', '2026-12-16', '2027-01-16']);
});

it('V635-03 far ahead: skips only the paid month', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'months', scheduleStartSixteenths());
    scheduleStartTick($user, $piggyBank, [6]);

    expect(scheduleStartRecalculate($user, $piggyBank, 50))->toBe([
        '2026-10-16', '2026-11-16', '2026-12-16', '2027-01-16', '2027-02-16',
        '2027-04-16', '2027-05-16', '2027-06-16', '2027-07-16', '2027-08-16',
    ]);
});

it('V635-04 chosen day: keeps the saver\'s day', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'months', [
        '2026-10-25', '2026-11-25', '2026-12-25', '2027-01-25', '2027-02-25', '2027-03-25',
    ], dayOfMonth: 25);

    expect(scheduleStartRecalculate($user, $piggyBank, 200))->toBe(['2026-10-25', '2026-11-25', '2026-12-25'])
        ->and($piggyBank->fresh()->reminder_day_of_month)->toBe(25);
});

it('V635-05 paid on another day: skips the month, not only the date', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'months', scheduleStartSixteenths());
    scheduleStartTick($user, $piggyBank, [2]);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_day_of_month' => 25])
        ->assertRedirect("/en/piggy-banks/{$piggyBank->id}");

    expect(scheduleStartRecalculate($user, $piggyBank, 200))->toBe(['2026-10-25', '2026-12-25', '2027-01-25']);
});

it('V635-06 the 31st over February: clamps in short months and recovers', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'months', [
        '2026-10-31', '2026-11-30', '2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31',
    ], dayOfMonth: 31);
    scheduleStartTick($user, $piggyBank, [1, 2]);

    expect(scheduleStartRecalculate($user, $piggyBank, 80))->toBe([
        '2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30',
    ]);
});

it('V635-07 one row at a month end: takes that row\'s day', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-30', 'months', ['2026-10-31', '2026-11-30', '2026-12-31']);
    scheduleStartTick($user, $piggyBank, [1, 3]);

    expect(scheduleStartRecalculate($user, $piggyBank, 50))->toBe(['2026-11-30', '2027-01-30'])
        ->and($piggyBank->fresh()->reminder_day_of_month)->toBeNull();
});

it('V635-08 due today: never places a saving today', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'months', [
        '2026-10-31', '2026-11-30', '2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31',
    ], dayOfMonth: 31);
    scheduleStartTick($user, $piggyBank, [1]);
    Carbon::setTestNow('2026-11-30');

    expect(scheduleStartRecalculate($user, $piggyBank, 200))->toBe(['2026-12-31', '2027-01-31', '2027-02-28']);
});

it('V635-09 behind: never places a saving in the past and keeps the day', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'months', scheduleStartSixteenths());
    Carbon::setTestNow('2026-12-20');

    expect(scheduleStartRecalculate($user, $piggyBank, 200))->toBe(['2027-01-16', '2027-02-16', '2027-03-16']);
});

it('V635-10 weekly: keeps the weekday and skips paid weeks', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'weeks', [
        '2026-10-19', '2026-10-26', '2026-11-02', '2026-11-09', '2026-11-16', '2026-11-23',
    ], weekday: 1);
    scheduleStartTick($user, $piggyBank, [1, 2]);

    expect(scheduleStartRecalculate($user, $piggyBank, 200))->toBe(['2026-11-02', '2026-11-09'])
        ->and($piggyBank->fresh()->reminder_weekday)->toBe(1);
});

it('V635-11 daily: skips paid days', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'days', [
        '2026-10-16', '2026-10-17', '2026-10-18', '2026-10-19', '2026-10-20',
        '2026-10-21', '2026-10-22', '2026-10-23', '2026-10-24', '2026-10-25',
    ]);
    scheduleStartTick($user, $piggyBank, [2, 3]);

    expect(scheduleStartRecalculate($user, $piggyBank, 200))->toBe(['2026-10-16', '2026-10-19', '2026-10-20', '2026-10-21']);
});

it('V635-12 yearly: skips a paid year', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'years', ['2026-10-16', '2027-10-16', '2028-10-16']);
    scheduleStartTick($user, $piggyBank, [2]);

    // 150, not the plan's own 100: a re-plan that would change nothing is refused since #573.
    // 200 is left, so 150 still gives two savings, 150 and 50.
    expect(scheduleStartRecalculate($user, $piggyBank, 150))->toBe(['2026-10-16', '2028-10-16']);
});

it('V635-13 resume, chosen day: keeps the saver\'s day', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'months', [
        '2026-10-25', '2026-11-25', '2026-12-25', '2027-01-25', '2027-02-25', '2027-03-25',
    ], dayOfMonth: 25);
    scheduleStartPause($user, $piggyBank);

    expect(scheduleStartResume($user, $piggyBank, '2026-11-03'))->toBe([
        1 => '2026-11-25', 2 => '2026-12-25', 3 => '2027-01-25',
        4 => '2027-02-25', 5 => '2027-03-25', 6 => '2027-04-25',
    ]);
});

it('V635-14 resume after ticking ahead: skips paid months and leaves the reminder day alone', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'months', scheduleStartSixteenths());
    scheduleStartTick($user, $piggyBank, [2, 3]);
    scheduleStartPause($user, $piggyBank);

    expect(scheduleStartResume($user, $piggyBank, '2026-10-20'))->toBe([
        1 => '2027-01-16', 4 => '2027-02-16', 5 => '2027-03-16', 6 => '2027-04-16',
    ])->and($piggyBank->fresh()->reminder_day_of_month)->toBeNull();
});

it('V635-15 resume weekly: keeps the weekday', function () {
    [$user, $piggyBank] = scheduleStartCase('2026-10-15', 'weeks', [
        '2026-10-19', '2026-10-26', '2026-11-02', '2026-11-09', '2026-11-16', '2026-11-23',
    ], weekday: 1);
    scheduleStartPause($user, $piggyBank);

    expect(scheduleStartResume($user, $piggyBank, '2026-10-28'))->toBe([
        1 => '2026-11-02', 2 => '2026-11-09', 3 => '2026-11-16',
        4 => '2026-11-23', 5 => '2026-11-30', 6 => '2026-12-07',
    ]);
});

it('starts after the saver\'s today when it is already the server\'s tomorrow', function () {
    // 20:00 UTC on 15 October is 07:00 on 16 October in Sydney.
    [$user, $piggyBank] = scheduleStartCase('2026-10-15 20:00:00 UTC', 'months', scheduleStartSixteenths(), timezone: 'Australia/Sydney');

    expect(scheduleStartRecalculate($user, $piggyBank, 200))->toBe(['2026-11-16', '2026-12-16', '2027-01-16']);
});

it('starts after the saver\'s today when it is still the server\'s yesterday', function () {
    // 03:00 UTC on 16 October is 20:00 on 15 October in Los Angeles.
    [$user, $piggyBank] = scheduleStartCase('2026-10-16 03:00:00 UTC', 'months', scheduleStartSixteenths(), timezone: 'America/Los_Angeles');

    expect(scheduleStartRecalculate($user, $piggyBank, 200))->toBe(['2026-10-16', '2026-11-16', '2026-12-16']);
});

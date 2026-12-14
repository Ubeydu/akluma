<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @param  array<int, string>  $pendingDates
 */
function resumeSchedulePiggyBank(User $user, string $frequency, array $pendingDates): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $user->id,
        'type' => 'scheduled',
        'selected_frequency' => $frequency,
        'status' => 'paused',
    ]);

    foreach (array_values($pendingDates) as $offset => $date) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => 'pending',
            'amount' => 100.00,
            'archived' => false,
        ]);
    }

    return $piggyBank;
}

/**
 * @return array<int, string>
 */
function resumeScheduleDates(PiggyBank $piggyBank): array
{
    return $piggyBank->scheduledSavings()
        ->where('status', ScheduledSaving::STATUS_PENDING)
        ->active()
        ->orderBy('saving_number')
        ->get()
        ->map(fn (ScheduledSaving $saving) => $saving->saving_date->toDateString())
        ->all();
}

it('gives a resumed month-end schedule exactly one saving per month', function () {
    app()->setLocale('en');
    // A plan on the 31st, resumed on 30 August: the 31st comes back after every short month.
    Carbon::setTestNow('2026-08-30');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = resumeSchedulePiggyBank($user, 'months', [
        '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30', '2026-07-31', '2026-08-31',
    ]);

    actingAs($user)
        ->patch("/en/piggy-banks/{$piggyBank->id}/resume")
        ->assertOk();

    expect(resumeScheduleDates($piggyBank))->toBe([
        '2026-08-31',
        '2026-09-30',
        '2026-10-31',
        '2026-11-30',
        '2026-12-31',
        '2027-01-31',
    ]);
});

it('never puts two pending savings in the same month after a resume', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-08-30');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = resumeSchedulePiggyBank($user, 'months', [
        '2026-03-15', '2026-04-15', '2026-05-15', '2026-06-15', '2026-07-15', '2026-08-15',
    ]);

    actingAs($user)
        ->patch("/en/piggy-banks/{$piggyBank->id}/resume")
        ->assertOk();

    $months = array_map(fn (string $date) => substr($date, 0, 7), resumeScheduleDates($piggyBank));

    expect($months)->toBe(array_unique($months))
        ->and($months)->toHaveCount(6);
});

it('clamps a leap day yearly schedule instead of overflowing into March', function () {
    app()->setLocale('en');
    // A yearly plan on 29 February, resumed on 1 March 2027: 28 February in common years.
    Carbon::setTestNow('2027-03-01');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = resumeSchedulePiggyBank($user, 'years', [
        '2027-02-28', '2028-02-29', '2029-02-28',
    ]);

    actingAs($user)
        ->patch("/en/piggy-banks/{$piggyBank->id}/resume")
        ->assertOk();

    expect(resumeScheduleDates($piggyBank))->toBe([
        '2028-02-29',
        '2029-02-28',
        '2030-02-28',
    ]);
});

it('leaves weekly and daily schedules on a fixed interval', function (string $frequency, array $expected) {
    app()->setLocale('en');
    // Resumed on Sunday 30 August: the weekly plan keeps its Wednesday.
    Carbon::setTestNow('2026-08-30');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = resumeSchedulePiggyBank($user, $frequency, ['2026-07-01', '2026-07-08', '2026-07-15']);

    actingAs($user)
        ->patch("/en/piggy-banks/{$piggyBank->id}/resume")
        ->assertOk();

    expect(resumeScheduleDates($piggyBank))->toBe($expected);
})->with([
    'weeks' => ['weeks', ['2026-09-02', '2026-09-09', '2026-09-16']],
    'days' => ['days', ['2026-08-31', '2026-09-01', '2026-09-02']],
]);

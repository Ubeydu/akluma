<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\SavingLoadService;
use Carbon\Carbon;

/**
 * SavingLoadService (#722): which payments count towards what active plans ask this month,
 * per week and over the next 12 months.
 *
 * The clock is Thursday 15 October 2026, so the window runs from 1 October 2026 to
 * 30 September 2027. Currencies are pinned, because the factory picks one at random.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function loadUser(string $timezone = 'UTC'): User
{
    return User::factory()->create(['timezone' => $timezone]);
}

function loadPlan(User $user, array $attributes = []): PiggyBank
{
    return PiggyBank::factory()->for($user)->active()->create(array_merge([
        'currency' => 'EUR',
        'selected_frequency' => 'months',
    ], $attributes));
}

function loadSaving(PiggyBank $piggyBank, string $date, float $amount, string $status = ScheduledSaving::STATUS_PENDING, bool $archived = false): ScheduledSaving
{
    return ScheduledSaving::factory()->for($piggyBank)->create([
        'saving_date' => $date,
        'amount' => $amount,
        'status' => $status,
        'archived' => $archived,
    ]);
}

/**
 * A classic piggy bank with a weekly 50.00 reminder on Fridays, saved on Thursday 8 October,
 * so its October dates are the 9th, 16th, 23rd and 30th.
 */
function loadClassic(User $user, array $attributes = []): PiggyBank
{
    return PiggyBank::factory()->for($user)->classic()->withClassicReminder('50.00', 'weeks', 5)->create(array_merge([
        'currency' => 'EUR',
        'starting_amount' => 0,
    ], $attributes));
}

/**
 * @return array<string, array<string, mixed>>
 */
function loadOf(User $user): array
{
    return app(SavingLoadService::class)->forUser($user)->keyBy('currency')->all();
}

it('counts a saved payment this month in this month and in the next 12 months', function () {
    $user = loadUser();
    $plan = loadPlan($user);
    loadSaving($plan, '2026-10-03', 100, ScheduledSaving::STATUS_SAVED);
    loadSaving($plan, '2026-10-20', 100);
    loadSaving($plan, '2026-11-03', 100);

    $load = loadOf($user)['EUR'];

    expect($load['this_month'])->toEqual(200)
        ->and($load['next_12_months'])->toEqual(300)
        ->and($load['yearly_plans'])->toBe([]);
});

it('counts the scheduled amount of a saved payment, not what was actually saved', function () {
    $user = loadUser();
    $saving = loadSaving(loadPlan($user), '2026-10-03', 40, ScheduledSaving::STATUS_SAVED);
    $saving->update(['saved_amount' => 55]);

    expect(loadOf($user)['EUR']['this_month'])->toEqual(40);
});

it('divides this month by the weeks in an average month for per week', function () {
    $user = loadUser();
    loadSaving(loadPlan($user), '2026-10-20', 200);

    // 200 / (365.25 / 7 / 12) = 45.9959..., rounded to the cent.
    expect(SavingLoadService::WEEKS_PER_MONTH)->toEqualWithDelta(4.3482, 0.0001)
        ->and(loadOf($user)['EUR']['per_week'])->toEqual(46.0);
});

it('leaves out skipped and archived payments', function () {
    $user = loadUser();
    $plan = loadPlan($user);
    loadSaving($plan, '2026-10-20', 100);
    loadSaving($plan, '2026-10-21', 70, ScheduledSaving::STATUS_SKIPPED);
    loadSaving($plan, '2026-10-22', 30, archived: true);
    loadSaving($plan, '2026-11-22', 30, ScheduledSaving::STATUS_SAVED, archived: true);

    $load = loadOf($user)['EUR'];

    expect($load['this_month'])->toEqual(100)
        ->and($load['next_12_months'])->toEqual(100);
});

it('leaves out paused, done and cancelled piggy banks, even with pending payments', function (string $status) {
    $user = loadUser();
    loadSaving(loadPlan($user, ['status' => $status]), '2026-10-20', 100);

    expect(loadOf($user))->toBe([]);
})->with(['paused', 'done', 'cancelled']);

it('leaves out overdue payments from earlier months and payments past the 12 months', function () {
    $user = loadUser();
    $plan = loadPlan($user);
    loadSaving($plan, '2026-09-30', 100);
    loadSaving($plan, '2026-10-01', 10);
    loadSaving($plan, '2027-09-30', 20);
    loadSaving($plan, '2027-10-01', 100);

    $load = loadOf($user)['EUR'];

    expect($load['this_month'])->toEqual(10)
        ->and($load['next_12_months'])->toEqual(30);
});

it('counts a yearly plan only in the next 12 months and names it', function () {
    $user = loadUser();
    loadSaving(loadPlan($user), '2026-10-20', 100);
    loadSaving(loadPlan($user, ['name' => 'Car insurance', 'selected_frequency' => 'years']), '2026-10-25', 600);

    $load = loadOf($user)['EUR'];

    expect($load['this_month'])->toEqual(100)
        ->and($load['per_week'])->toEqual(23.0)
        ->and($load['next_12_months'])->toEqual(700)
        ->and($load['yearly_plans'])->toHaveCount(1)
        ->and($load['yearly_plans'][0]['name'])->toBe('Car insurance')
        ->and($load['yearly_plans'][0]['amount'])->toEqual(600)
        ->and($load['yearly_plans'][0]['date']->toDateString())->toBe('2026-10-25');
});

it('keeps currencies apart and orders them by code', function () {
    $user = loadUser();
    loadSaving(loadPlan($user, ['currency' => 'GBP']), '2026-10-20', 300);
    loadSaving(loadPlan($user, ['currency' => 'EUR']), '2026-10-20', 100);

    $rows = app(SavingLoadService::class)->forUser($user);

    expect($rows->pluck('currency')->all())->toBe(['EUR', 'GBP'])
        ->and($rows[0]['this_month'])->toEqual(100)
        ->and($rows[1]['this_month'])->toEqual(300);
});

it('places the month boundary in the user\'s own timezone', function () {
    // 20:00 UTC on 31 October is already 05:00 on 1 November in Tokyo.
    Carbon::setTestNow(Carbon::parse('2026-10-31 20:00:00', 'UTC'));
    $user = loadUser('Asia/Tokyo');
    $plan = loadPlan($user);
    loadSaving($plan, '2026-10-31', 100);
    loadSaving($plan, '2026-11-01', 40);

    $load = loadOf($user)['EUR'];

    expect($load['this_month'])->toEqual(40)
        ->and($load['next_12_months'])->toEqual(40);
});

it('counts each date of a classic reminder at the reminder amount', function () {
    $user = loadUser();
    loadClassic($user);

    $load = loadOf($user)['EUR'];

    // Fridays 9 October 2026 to 24 September 2027: 51 dates.
    expect($load['this_month'])->toEqual(200)
        ->and($load['next_12_months'])->toEqual(2550);
});

it('caps a classic reminder at what is left to its target, in date order', function () {
    $user = loadUser();
    $piggyBank = loadClassic($user, ['classic_target' => 400]);
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $user->id,
        'type' => 'manual_add',
        'amount' => 225,
    ]);

    $load = loadOf($user)['EUR'];

    // 175 left: 50, 50, 50 and the last 25 of the fourth Friday.
    expect($load['this_month'])->toEqual(175)
        ->and($load['next_12_months'])->toEqual(175);
});

it('counts nothing for a switched-off or reached classic reminder', function () {
    $user = loadUser();
    loadClassic($user, ['classic_reminder_enabled' => false]);
    $reached = loadClassic($user, ['classic_target' => 100]);
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $reached->id,
        'user_id' => $user->id,
        'type' => 'manual_add',
        'amount' => 100,
    ]);

    expect(loadOf($user))->toBe([]);
});

it('counts no date on or before the day a classic reminder was saved', function () {
    $user = loadUser();
    loadClassic($user, ['classic_reminder_changed_at' => Carbon::parse('2026-10-30 12:00:00', 'UTC')]);

    $load = loadOf($user)['EUR'];

    // The 30th is the day it was saved, so the first date is Friday 6 November.
    expect($load['this_month'])->toEqual(0)
        ->and($load['next_12_months'])->toEqual(2350);
});

it('adds a scheduled plan and a classic reminder in the same currency together', function () {
    $user = loadUser();
    loadSaving(loadPlan($user), '2026-10-20', 100);
    loadClassic($user, ['classic_target' => 150]);

    expect(loadOf($user)['EUR']['this_month'])->toEqual(250);
});

it('builds the guest example through the same sums, with one yearly plan', function () {
    $rows = app(SavingLoadService::class)->example();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['currency'])->toBe('USD')
        ->and($rows[0]['this_month'])->toBeGreaterThan(0)
        ->and($rows[0]['yearly_plans'])->toHaveCount(1)
        ->and($rows[0]['next_12_months'])->toBeGreaterThan($rows[0]['this_month'] + $rows[0]['yearly_plans'][0]['amount']);
});

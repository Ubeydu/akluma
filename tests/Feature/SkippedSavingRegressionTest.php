<?php

use App\Enums\ReplanMode;
use App\Jobs\SendSavingReminderJob;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\DashboardStatsService;
use App\Services\ReminderDayService;
use App\Services\ScheduleRecalculationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

/**
 * A skipped saving (#572) against every flow that reads or rewrites the schedule.
 *
 * None of these flows was changed for skipping: each already filters on
 * status = 'pending', so a third status drops out of them. These tests pin that, so a
 * later change to one of them cannot quietly start treating a skipped saving as due.
 */
afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A monthly piggy bank with a €1,000 goal: #1 skipped, #2 to #4 pending, €250 each.
 *
 * @param  array<int, string>  $dates  Due dates for #1 to #4
 * @return array{0: User, 1: PiggyBank, 2: array<int, ScheduledSaving>}
 */
function skippedRegressionPiggyBank(array $dates, string $status = 'active'): array
{
    $user = User::factory()->create([
        'timezone' => 'UTC',
        'notification_preferences' => json_encode([
            'email' => ['enabled' => true],
            'sms' => ['enabled' => false],
            'push' => ['enabled' => false],
        ]),
    ]);

    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => $status,
        'selected_frequency' => 'months',
        'currency' => 'EUR',
        'starting_amount' => 0,
        'final_total' => 1000,
        'uptodate_final_total' => null,
    ]);

    $savings = [];
    foreach ($dates as $offset => $date) {
        $savings[$offset + 1] = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => $offset === 0 ? 'skipped' : 'pending',
            'amount' => '250.00',
            'archived' => false,
        ]);
    }

    return [$user, $piggyBank, $savings];
}

it('drops a piggy bank off the past-due list once its only overdue saving is skipped', function () {
    [$user] = skippedRegressionPiggyBank(['2026-10-23', '2026-11-23', '2026-12-23', '2027-01-23']);
    Carbon::setTestNow('2026-11-01 12:00:00');

    expect(app(DashboardStatsService::class)->pastDueSavings($user)['rows'])->toBeEmpty();
});

it('still lists the piggy bank while another saving is overdue, without counting the skipped one', function () {
    [$user] = skippedRegressionPiggyBank(['2026-10-23', '2026-11-23', '2026-12-23', '2027-01-23']);
    Carbon::setTestNow('2026-11-30 12:00:00');

    $rows = app(DashboardStatsService::class)->pastDueSavings($user)['rows'];

    expect($rows)->toHaveCount(1)
        ->and($rows->first()['overdue_count'])->toBe(1)
        ->and($rows->first()['overdue_total'])->toEqual(250.0);
});

it('sends no reminder for a skipped saving on its due date', function () {
    Queue::fake();
    Carbon::setTestNow('2026-11-23 12:00:00');
    [, , $savings] = skippedRegressionPiggyBank(['2026-11-23', '2026-12-23', '2027-01-23', '2027-02-23']);

    $this->artisan('app:send-saving-reminders --force');

    Queue::assertNotPushed(SendSavingReminderJob::class);
    expect($savings[1]->fresh()->status)->toBe('skipped');
});

it('still sends the reminder for a pending saving due the same day', function () {
    Queue::fake();
    Carbon::setTestNow('2026-11-23 12:00:00');
    [, , $savings] = skippedRegressionPiggyBank(['2026-11-23', '2026-12-23', '2027-01-23', '2027-02-23']);
    $savings[1]->update(['status' => 'pending']);

    $this->artisan('app:send-saving-reminders --force');

    Queue::assertPushed(SendSavingReminderJob::class);
});

it('keeps a skipped saving as history through a later recalculation', function () {
    [, $piggyBank, $savings] = skippedRegressionPiggyBank(['2026-10-23', '2026-11-23', '2026-12-23', '2027-01-23']);
    Carbon::setTestNow('2026-11-01 12:00:00');

    skippedRegressionReplan($piggyBank, 200);

    $skipped = $savings[1]->fresh();

    expect($skipped->archived)->toBeFalse()
        ->and($skipped->status)->toBe('skipped')
        ->and((string) $skipped->amount)->toBe('250.00')
        ->and($skipped->saving_date->toDateString())->toBe('2026-10-23')
        ->and($savings[2]->fresh()->archived)->toBeTrue();
});

it('leaves a skipped saving on its date when the piggy bank is resumed', function () {
    [$user, $piggyBank, $savings] = skippedRegressionPiggyBank(['2026-07-23', '2026-08-23', '2026-09-23', '2026-10-23'], 'paused');
    Carbon::setTestNow('2026-08-30');

    actingAs($user)->patch("/en/piggy-banks/{$piggyBank->id}/resume")->assertSuccessful();

    expect($savings[1]->fresh()->saving_date->toDateString())->toBe('2026-07-23')
        ->and($savings[1]->fresh()->status)->toBe('skipped')
        ->and($savings[2]->fresh()->saving_date->toDateString())->not->toBe('2026-08-23');
});

it('leaves a skipped saving on its date when the reminder day moves', function () {
    [, $piggyBank, $savings] = skippedRegressionPiggyBank(['2026-11-23', '2026-12-23', '2027-01-23', '2027-02-23']);
    Carbon::setTestNow('2026-11-01 12:00:00');

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 5);

    expect($savings[1]->fresh()->saving_date->toDateString())->toBe('2026-11-23')
        ->and($savings[2]->fresh()->saving_date->toDateString())->toBe('2026-12-05');
});

/**
 * Change the amount per saving the way "Change Your Plan" does (#573): the plan is worked
 * out first, then stored with its fingerprint.
 */
function skippedRegressionReplan(PiggyBank $piggyBank, int $amount): void
{
    $service = app(ScheduleRecalculationService::class);

    $service->apply($piggyBank, ReplanMode::Amount, (string) $amount, $service->plan($piggyBank, ReplanMode::Amount, (string) $amount)->fingerprint());
}

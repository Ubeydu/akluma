<?php

namespace Tests\Unit;

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ReminderDayService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * PiggyBankFactory randomizes both selected_frequency and status, so every test
 * pins them explicitly or it passes on a dice roll.
 *
 * UserFactory randomizes the timezone, and the service decides "today" in it (#577), so the
 * owner is pinned too. A bare test date is midnight UTC, 03:00 in Europe/Istanbul, so an
 * Istanbul owner is on the same date; a test about a saver elsewhere passes its own timezone.
 */
function reminderDayPiggyBank(array $attributes = [], string $timezone = 'Europe/Istanbul'): PiggyBank
{
    return PiggyBank::factory()->create(array_merge([
        'user_id' => User::factory()->create(['timezone' => $timezone])->id,
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'status' => 'active',
    ], $attributes));
}

/**
 * ScheduledSavingFactory randomizes saving_number and saving_date, so both are pinned here.
 *
 * @param  array<int, string>  $dates
 */
function reminderDaySavings(PiggyBank $piggyBank, array $dates, string $status = 'pending', int $startNumber = 1): void
{
    foreach (array_values($dates) as $offset => $date) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $startNumber + $offset,
            'saving_date' => $date,
            'status' => $status,
            'amount' => 100.00,
            'archived' => false,
        ]);
    }
}

/**
 * @return array<int, string>
 */
function reminderDayDates(PiggyBank $piggyBank): array
{
    return $piggyBank->scheduledSavings()
        ->where('status', ScheduledSaving::STATUS_PENDING)
        ->active()
        ->orderBy('saving_number')
        ->get()
        ->map(fn (ScheduledSaving $saving) => $saving->saving_date->toDateString())
        ->all();
}

// ──────────────────────────────────────────────────
// Month-end arithmetic
// ──────────────────────────────────────────────────

test('day 31 clamps in short months and recovers the chosen day afterwards', function () {
    Carbon::setTestNow('2026-01-15');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, [
        '2026-01-20', '2026-02-20', '2026-03-20', '2026-04-20', '2026-05-20', '2026-06-20',
    ]);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 31);

    expect(reminderDayDates($piggyBank))->toBe([
        '2026-01-31',
        '2026-02-28',
        '2026-03-31',
        '2026-04-30',
        '2026-05-31',
        '2026-06-30',
    ]);
});

test('day 29 clamps to February 28 in a non leap year', function () {
    Carbon::setTestNow('2026-01-15');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-01-20', '2026-02-20', '2026-03-20']);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 29);

    expect(reminderDayDates($piggyBank))->toBe(['2026-01-29', '2026-02-28', '2026-03-29']);
});

test('day 29 survives February in a leap year', function () {
    Carbon::setTestNow('2028-01-15');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2028-01-20', '2028-02-20', '2028-03-20']);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 29);

    expect(reminderDayDates($piggyBank))->toBe(['2028-01-29', '2028-02-29', '2028-03-29']);
});

// ──────────────────────────────────────────────────
// Every saving keeps its own month
// ──────────────────────────────────────────────────

test('savings whose date has already passed are left alone entirely', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-05-17', '2026-06-17', '2026-07-17']);

    // A reminder went out for May and was never acted on. Moving the row would wipe that
    // record to change a date that can never fire a reminder again either way.
    $may = $piggyBank->scheduledSavings()->orderBy('saving_number')->first();
    $may->notification_statuses = json_encode([
        'email' => ['sent' => true, 'sent_at' => '2026-05-17 09:00:00'],
    ]);
    $may->save();

    $shifted = app(ReminderDayService::class)->updateReminderDay($piggyBank, 25);

    expect(reminderDayDates($piggyBank))->toBe(['2026-05-17', '2026-06-17', '2026-07-17'])
        ->and($shifted)->toBe(0)
        ->and($may->fresh()->notification_statuses)->not->toBeNull()
        ->and($piggyBank->fresh()->reminder_day_of_month)->toBe(25);
});

test('a mixed schedule moves only the savings that can still be reminded', function () {
    Carbon::setTestNow('2026-08-12');
    $piggyBank = reminderDayPiggyBank();
    // This is the exact shape of the real piggy bank #9 used for manual verification.
    reminderDaySavings($piggyBank, [
        '2026-05-17', '2026-06-17', '2026-07-17', '2026-08-17', '2026-09-17', '2026-10-17',
    ]);

    $shifted = app(ReminderDayService::class)->updateReminderDay($piggyBank, 25);

    expect(reminderDayDates($piggyBank))->toBe([
        '2026-05-17', '2026-06-17', '2026-07-17', '2026-08-25', '2026-09-25', '2026-10-25',
    ])->and($shifted)->toBe(3);
});

test('an overdue saving still moves when the chosen day is later in its own month', function () {
    Carbon::setTestNow('2026-08-12');
    $piggyBank = reminderDayPiggyBank();
    // Overdue, but the 25th of August has not happened yet, so this one becomes remindable.
    reminderDaySavings($piggyBank, ['2026-08-05', '2026-09-05']);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 25);

    expect(reminderDayDates($piggyBank))->toBe(['2026-08-25', '2026-09-25']);
});

test('a schedule with a gap keeps the gap', function () {
    Carbon::setTestNow('2026-08-12');
    $piggyBank = reminderDayPiggyBank();
    // No September row. A re-anchoring rule would silently close this.
    reminderDaySavings($piggyBank, ['2026-08-17', '2026-10-17', '2026-11-17']);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 25);

    expect(reminderDayDates($piggyBank))->toBe(['2026-08-25', '2026-10-25', '2026-11-25']);
});

test('a pending saving sharing a month with a saved one keeps its month', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-08-03'], 'saved', 1);
    reminderDaySavings($piggyBank, ['2026-08-20', '2026-09-20'], 'pending', 2);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 25);

    // August already held both rows before the change, so nothing new is created here.
    expect(reminderDayDates($piggyBank))->toBe(['2026-08-25', '2026-09-25']);
});

// ──────────────────────────────────────────────────
// A live reminder is never turned into a dead one
// ──────────────────────────────────────────────────

test('a live saving stays put when the chosen day has already passed in its month', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-08-20', '2026-09-20', '2026-10-20']);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 5);

    // 5 August is behind us, so August's reminder keeps its existing date and fires as
    // planned. The chosen day takes effect from September.
    expect(reminderDayDates($piggyBank))->toBe(['2026-08-20', '2026-09-05', '2026-10-05']);
});

test('a saving due today is never moved into the past', function () {
    Carbon::setTestNow('2026-08-12');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-08-12', '2026-09-12']);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 3);

    // The 9am reminder for today may not have gone out yet, and a past date is unreachable
    // for the reminder query forever.
    expect(reminderDayDates($piggyBank))->toBe(['2026-08-12', '2026-09-03']);
});

test('a saving due today still moves forward when the chosen day is ahead', function () {
    Carbon::setTestNow('2026-08-12');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-08-12', '2026-09-12']);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 20);

    expect(reminderDayDates($piggyBank))->toBe(['2026-08-20', '2026-09-20']);
});

test('a chosen day landing exactly on today does not move a live saving', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-08-20', '2026-09-20']);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 11);

    expect(reminderDayDates($piggyBank))->toBe(['2026-08-20', '2026-09-11']);
});

// ──────────────────────────────────────────────────
// Row selection
// ──────────────────────────────────────────────────

test('saved and archived rows are left untouched', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-02-17'], 'saved', 1);
    reminderDaySavings($piggyBank, ['2026-09-17', '2026-10-17'], 'pending', 2);

    $archived = ScheduledSaving::factory()->archived()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 4,
        'saving_date' => '2026-03-17',
        'status' => 'pending',
    ]);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 20);

    expect(reminderDayDates($piggyBank))->toBe(['2026-09-20', '2026-10-20'])
        ->and($archived->fresh()->saving_date->toDateString())->toBe('2026-03-17')
        ->and($piggyBank->scheduledSavings()->where('status', 'saved')->first()->saving_date->toDateString())
        ->toBe('2026-02-17');
});

test('legacy rows with a null archived flag are shifted', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-09-17', '2026-10-17']);

    // Rows predating the archived column carry NULL, which the reminder query treats as live.
    DB::table('scheduled_savings')->where('piggy_bank_id', $piggyBank->id)->update(['archived' => null]);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 20);

    expect(reminderDayDates($piggyBank))->toBe(['2026-09-20', '2026-10-20']);
});

// ──────────────────────────────────────────────────
// Side effects
// ──────────────────────────────────────────────────

test('notification tracking is reset so the reminder fires on the new date', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-09-17']);

    $saving = $piggyBank->scheduledSavings()->first();
    $saving->notification_statuses = json_encode([
        'email' => ['sent' => true, 'sent_at' => '2026-08-01 09:00:00'],
    ]);
    $saving->notification_attempts = json_encode(['email' => 1]);
    $saving->save();

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 20);

    expect($saving->fresh()->notification_statuses)->toBeNull()
        ->and($saving->fresh()->notification_attempts)->toBeNull();
});

test('a saving that does not move keeps its notification tracking', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    // Already on the chosen day, so there is nothing to change and nothing to reset.
    reminderDaySavings($piggyBank, ['2026-05-25', '2026-09-17']);

    $untouched = $piggyBank->scheduledSavings()->orderBy('saving_number')->first();
    $untouched->notification_statuses = json_encode([
        'email' => ['sent' => true, 'sent_at' => '2026-05-25 09:00:00'],
    ]);
    $untouched->save();

    $shifted = app(ReminderDayService::class)->updateReminderDay($piggyBank, 25);

    expect($untouched->fresh()->saving_date->toDateString())->toBe('2026-05-25')
        ->and($untouched->fresh()->notification_statuses)->not->toBeNull()
        ->and($shifted)->toBe(1);
});

test('the chosen day is persisted on the piggy bank', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-09-17']);

    expect($piggyBank->reminder_day_of_month)->toBeNull();

    $shifted = app(ReminderDayService::class)->updateReminderDay($piggyBank, 20);

    expect($piggyBank->fresh()->reminder_day_of_month)->toBe(20)
        ->and($shifted)->toBe(1);
});

test('the day is still saved when no saving actually moves', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-08-20']);

    $shifted = app(ReminderDayService::class)->updateReminderDay($piggyBank, 5);

    expect($shifted)->toBe(0)
        ->and(reminderDayDates($piggyBank))->toBe(['2026-08-20'])
        ->and($piggyBank->fresh()->reminder_day_of_month)->toBe(5);
});

test('amounts and saving numbers are never touched', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-09-17', '2026-10-17']);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 20);

    $savings = $piggyBank->scheduledSavings()->orderBy('saving_number')->get();

    expect($savings->pluck('saving_number')->all())->toBe([1, 2])
        ->and($savings->pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([100.00, 100.00])
        ->and($piggyBank->fresh()->uptodate_final_total)->toBeNull();
});

// ──────────────────────────────────────────────────
// Refusals
// ──────────────────────────────────────────────────

test('a reminder already in flight refuses the change and leaves dates alone', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-08-11', '2026-09-11']);

    $saving = $piggyBank->scheduledSavings()->orderBy('saving_number')->first();
    $saving->notification_statuses = json_encode([
        'email' => ['sent' => false, 'sent_at' => null, 'processing' => true],
    ]);
    $saving->save();

    expect(fn () => app(ReminderDayService::class)->updateReminderDay($piggyBank, 20))
        ->toThrow(InvalidArgumentException::class);

    expect(reminderDayDates($piggyBank))->toBe(['2026-08-11', '2026-09-11'])
        ->and($piggyBank->fresh()->reminder_day_of_month)->toBeNull();
});

test('a reminder in flight on a saving that would not move does not block the change', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-08-11', '2026-09-11']);

    // Today's saving stays put for day 5, so its live job is never disturbed.
    $saving = $piggyBank->scheduledSavings()->orderBy('saving_number')->first();
    $saving->notification_statuses = json_encode([
        'email' => ['sent' => false, 'sent_at' => null, 'processing' => true],
    ]);
    $saving->save();

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 5);

    expect(reminderDayDates($piggyBank))->toBe(['2026-08-11', '2026-09-05'])
        ->and($saving->fresh()->notification_statuses)->not->toBeNull();
});

test('a piggy bank with no pending savings is refused', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-02-17'], 'saved');

    expect(fn () => app(ReminderDayService::class)->updateReminderDay($piggyBank, 20))
        ->toThrow(InvalidArgumentException::class);
});

test('non monthly frequencies are refused', function (string $frequency) {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => $frequency]);
    reminderDaySavings($piggyBank, ['2026-09-17']);

    expect(fn () => app(ReminderDayService::class)->updateReminderDay($piggyBank, 20))
        ->toThrow(InvalidArgumentException::class);
})->with(['weeks', 'two_weeks', 'days', 'years']);

test('inactive piggy banks are refused', function (string $status) {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank(['status' => $status]);
    reminderDaySavings($piggyBank, ['2026-09-17']);

    expect(fn () => app(ReminderDayService::class)->updateReminderDay($piggyBank, 20))
        ->toThrow(InvalidArgumentException::class);
})->with(['paused', 'done', 'cancelled']);

test('classic piggy banks are refused', function () {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = PiggyBank::factory()->classic()->create();

    expect(fn () => app(ReminderDayService::class)->updateReminderDay($piggyBank, 20))
        ->toThrow(InvalidArgumentException::class);
});

test('days outside 1 to 31 are refused', function (int $day) {
    Carbon::setTestNow('2026-08-11');
    $piggyBank = reminderDayPiggyBank();
    reminderDaySavings($piggyBank, ['2026-09-17']);

    expect(fn () => app(ReminderDayService::class)->updateReminderDay($piggyBank, $day))
        ->toThrow(InvalidArgumentException::class);
})->with([0, -1, 32, 99]);

// ──────────────────────────────────────────────────
// Weekly schedules (#577): every saving keeps its own Monday to Sunday week
// ──────────────────────────────────────────────────

test('a weekly saving moves to the chosen weekday inside its own week', function () {
    // Saturday 17 October. The local piggy bank 10 shape: Sundays from tomorrow.
    Carbon::setTestNow('2026-10-17');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks']);
    reminderDaySavings($piggyBank, ['2026-10-18', '2026-10-25', '2026-11-01']);

    $shifted = app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 1);

    // Monday 12 October is behind us, so this week's Sunday keeps its date. The later
    // savings move back six days to the Monday of their own week.
    expect(reminderDayDates($piggyBank))->toBe(['2026-10-18', '2026-10-19', '2026-10-26'])
        ->and($shifted)->toBe(2);
});

test('a weekly saving moves forward when the chosen weekday is later in its week', function () {
    Carbon::setTestNow('2026-10-17');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks']);
    reminderDaySavings($piggyBank, ['2026-10-19', '2026-10-26']);

    app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 5);

    expect(reminderDayDates($piggyBank))->toBe(['2026-10-23', '2026-10-30']);
});

test('an overdue weekly saving still moves when the chosen weekday is later in its week', function () {
    // Wednesday 14 October; Monday's saving is overdue but Friday has not happened yet.
    Carbon::setTestNow('2026-10-14');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks']);
    reminderDaySavings($piggyBank, ['2026-10-12', '2026-10-19']);

    app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 5);

    expect(reminderDayDates($piggyBank))->toBe(['2026-10-16', '2026-10-23']);
});

test('a weekly saving due today is never moved into the past', function () {
    Carbon::setTestNow('2026-10-14');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks']);
    reminderDaySavings($piggyBank, ['2026-10-14', '2026-10-21']);

    app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 1);

    expect(reminderDayDates($piggyBank))->toBe(['2026-10-14', '2026-10-19']);
});

test('a chosen weekday landing exactly on today does not move a live weekly saving', function () {
    Carbon::setTestNow('2026-10-14');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks']);
    reminderDaySavings($piggyBank, ['2026-10-16', '2026-10-23']);

    app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 3);

    expect(reminderDayDates($piggyBank))->toBe(['2026-10-16', '2026-10-21']);
});

test('a weekly change keeps the row count, amounts, numbers and saved rows', function () {
    Carbon::setTestNow('2026-10-17');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks']);
    reminderDaySavings($piggyBank, ['2026-10-11'], 'saved', 1);
    reminderDaySavings($piggyBank, ['2026-10-18', '2026-10-25', '2026-11-01'], 'pending', 2);

    $countBefore = $piggyBank->scheduledSavings()->count();

    app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 4);

    $savings = $piggyBank->scheduledSavings()->orderBy('saving_number')->get();

    expect($savings)->toHaveCount($countBefore)
        ->and($savings->pluck('saving_number')->all())->toBe([1, 2, 3, 4])
        ->and($savings->pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([100.00, 100.00, 100.00, 100.00])
        ->and($savings->first()->saving_date->toDateString())->toBe('2026-10-11')
        // Thursday 15 October has passed, so this week's saving keeps its Sunday.
        ->and(reminderDayDates($piggyBank))->toBe(['2026-10-18', '2026-10-22', '2026-10-29']);
});

test('a moved weekly saving has its notification tracking reset', function () {
    Carbon::setTestNow('2026-10-17');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks']);
    reminderDaySavings($piggyBank, ['2026-10-25']);

    $saving = $piggyBank->scheduledSavings()->first();
    $saving->notification_statuses = json_encode([
        'email' => ['sent' => true, 'sent_at' => '2026-10-01 09:00:00'],
    ]);
    $saving->notification_attempts = json_encode(['email' => 1]);
    $saving->save();

    app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 3);

    expect($saving->fresh()->saving_date->toDateString())->toBe('2026-10-21')
        ->and($saving->fresh()->notification_statuses)->toBeNull()
        ->and($saving->fresh()->notification_attempts)->toBeNull();
});

test('the chosen weekday is persisted and the day of month left alone', function () {
    Carbon::setTestNow('2026-10-17');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks']);
    reminderDaySavings($piggyBank, ['2026-10-25']);

    app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 2);

    expect($piggyBank->fresh()->reminder_weekday)->toBe(2)
        ->and($piggyBank->fresh()->reminder_day_of_month)->toBeNull();
});

test('a reminder in flight refuses a weekly change and leaves dates alone', function () {
    Carbon::setTestNow('2026-10-17');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks']);
    reminderDaySavings($piggyBank, ['2026-10-17', '2026-10-24']);

    // Today's saving has its reminder job running and would move to tomorrow, Sunday.
    $saving = $piggyBank->scheduledSavings()->orderBy('saving_number')->first();
    $saving->notification_statuses = json_encode([
        'email' => ['sent' => false, 'sent_at' => null, 'processing' => true],
    ]);
    $saving->save();

    expect(fn () => app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 7))
        ->toThrow(InvalidArgumentException::class);

    expect(reminderDayDates($piggyBank))->toBe(['2026-10-17', '2026-10-24'])
        ->and($piggyBank->fresh()->reminder_weekday)->toBeNull();
});

test('an every-two-weeks saving moves to the chosen weekday inside its own week', function () {
    // Saturday 17 October; every second Sunday from tomorrow (#1092).
    Carbon::setTestNow('2026-10-17');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'two_weeks']);
    reminderDaySavings($piggyBank, ['2026-10-18', '2026-11-01', '2026-11-15']);

    $shifted = app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 1);

    // Monday 12 October is behind us, so this week's Sunday keeps its date. The later
    // savings move to the Monday of their own week and stay 14 days apart.
    expect(reminderDayDates($piggyBank))->toBe(['2026-10-18', '2026-10-26', '2026-11-09'])
        ->and($shifted)->toBe(2)
        ->and($piggyBank->fresh()->reminder_weekday)->toBe(1)
        ->and($piggyBank->fresh()->reminder_day_of_month)->toBeNull();
});

test('an every-two-weeks saving moves forward when the chosen weekday is later in its week', function () {
    Carbon::setTestNow('2026-10-17');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'two_weeks']);
    reminderDaySavings($piggyBank, ['2026-10-19', '2026-11-02', '2026-11-16']);

    app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 5);

    expect(reminderDayDates($piggyBank))->toBe(['2026-10-23', '2026-11-06', '2026-11-20']);
});

test('an every-two-weeks plan is refused a day of the month', function () {
    Carbon::setTestNow('2026-10-17');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'two_weeks']);
    reminderDaySavings($piggyBank, ['2026-10-25']);

    expect(fn () => app(ReminderDayService::class)->updateReminderDay($piggyBank, 20))
        ->toThrow(InvalidArgumentException::class);

    expect(reminderDayDates($piggyBank))->toBe(['2026-10-25']);
});

test('non weekly frequencies are refused a weekday', function (string $frequency) {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => $frequency]);
    reminderDaySavings($piggyBank, ['2026-10-25']);

    expect(fn () => app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 3))
        ->toThrow(InvalidArgumentException::class, 'You can only choose a reminder day on a weekly or monthly saving schedule.');

    expect(reminderDayDates($piggyBank))->toBe(['2026-10-25']);
})->with(['months', 'days', 'years']);

test('inactive weekly piggy banks are refused', function (string $status) {
    Carbon::setTestNow('2026-10-17');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks', 'status' => $status]);
    reminderDaySavings($piggyBank, ['2026-10-25']);

    expect(fn () => app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 3))
        ->toThrow(InvalidArgumentException::class);
})->with(['paused', 'done', 'cancelled']);

test('classic piggy banks are refused a weekday', function () {
    Carbon::setTestNow('2026-10-17');
    $piggyBank = PiggyBank::factory()->classic()->create();

    expect(fn () => app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 3))
        ->toThrow(InvalidArgumentException::class);
});

test('weekdays outside 1 to 7 are refused', function (int $weekday) {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks']);
    reminderDaySavings($piggyBank, ['2026-10-25']);

    expect(fn () => app(ReminderDayService::class)->updateReminderWeekday($piggyBank, $weekday))
        ->toThrow(InvalidArgumentException::class, 'Please choose a day of the week.');
})->with([0, -1, 8, 31]);

// ──────────────────────────────────────────────────
// "Today" is the saver's, not the server's (#577, #750)
// ──────────────────────────────────────────────────

test('a far east saver keeps a monthly saving that would land on their today', function () {
    // 20:00 UTC on 11 August is 10:00 on 12 August in Kiritimati: the 9am reminder for the
    // 12th has already gone, so a saving moved there would never be reminded.
    Carbon::setTestNow(Carbon::parse('2026-08-11 20:00:00', 'UTC'));
    $piggyBank = reminderDayPiggyBank([], 'Pacific/Kiritimati');
    reminderDaySavings($piggyBank, ['2026-08-20', '2026-09-20']);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 12);

    expect(reminderDayDates($piggyBank))->toBe(['2026-08-20', '2026-09-12']);
});

test('a far west saver can move a monthly saving to their tomorrow', function () {
    // 01:00 UTC on 12 August is still 21:00 on 11 August in New York, so the 12th is ahead.
    Carbon::setTestNow(Carbon::parse('2026-08-12 01:00:00', 'UTC'));
    $piggyBank = reminderDayPiggyBank([], 'America/New_York');
    reminderDaySavings($piggyBank, ['2026-08-20', '2026-09-20']);

    app(ReminderDayService::class)->updateReminderDay($piggyBank, 12);

    expect(reminderDayDates($piggyBank))->toBe(['2026-08-12', '2026-09-12']);
});

test('a far east saver keeps a weekly saving that would land on their today', function () {
    // 20:00 UTC on Saturday 17 October is 10:00 on Sunday 18 October in Kiritimati.
    Carbon::setTestNow(Carbon::parse('2026-10-17 20:00:00', 'UTC'));
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks'], 'Pacific/Kiritimati');
    reminderDaySavings($piggyBank, ['2026-10-13', '2026-10-20']);

    app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 7);

    expect(reminderDayDates($piggyBank))->toBe(['2026-10-13', '2026-10-25']);
});

test('a far west saver can move a weekly saving to their tomorrow', function () {
    // 01:00 UTC on Sunday 18 October is still 21:00 on Saturday 17 October in New York.
    Carbon::setTestNow(Carbon::parse('2026-10-18 01:00:00', 'UTC'));
    $piggyBank = reminderDayPiggyBank(['selected_frequency' => 'weeks'], 'America/New_York');
    reminderDaySavings($piggyBank, ['2026-10-13', '2026-10-20']);

    app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 7);

    expect(reminderDayDates($piggyBank))->toBe(['2026-10-18', '2026-10-25']);
});

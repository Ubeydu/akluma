<?php

use App\Helpers\TimezoneHelper;
use App\Jobs\SendSavingReminderJob;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Writes the timezone through the query builder so the User mutator cannot canonicalise
 * it. That is what a row created before #493 looks like, and it is the only way to reach
 * the command's fallback branch now that every Eloquent write normalises.
 *
 * The saving defaults to the user's own local today, which is the date the command
 * matches against (#480), resolved the same way the command resolves it.
 */
function savingForStoredTimezone(string $timezone, ?string $savingDate = null): ScheduledSaving
{
    $user = User::factory()->create([
        'notification_preferences' => json_encode([
            'email' => ['enabled' => true],
            'sms' => ['enabled' => false],
            'push' => ['enabled' => false],
        ]),
    ]);

    DB::table('users')->where('id', $user->id)->update(['timezone' => $timezone]);

    $piggyBank = PiggyBank::factory()->active()->create(['user_id' => $user->id]);

    return ScheduledSaving::create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'amount' => 100,
        'status' => 'pending',
        'saving_date' => $savingDate ?? TimezoneHelper::localNow($timezone)->toDateString(),
        'archived' => false,
    ]);
}

test('a reminder is still dispatched when the stored timezone resolves nowhere', function () {
    Queue::fake();

    savingForStoredTimezone('Not/A/Zone');

    $this->artisan('app:send-saving-reminders --force');

    Queue::assertPushed(SendSavingReminderJob::class);
});

test('a reminder is dispatched for a deprecated alias the host may not resolve', function () {
    Queue::fake();

    savingForStoredTimezone('Asia/Calcutta');

    $this->artisan('app:send-saving-reminders --force');

    Queue::assertPushed(SendSavingReminderJob::class);
});

test('an unresolvable timezone is reported rather than silently dropped', function () {
    Queue::fake();

    savingForStoredTimezone('Not/A/Zone');

    $this->artisan('app:send-saving-reminders --force')
        ->expectsOutputToContain('Falling back to UTC');
});

test('a canonical timezone still dispatches normally', function () {
    Queue::fake();

    savingForStoredTimezone('Pacific/Auckland');

    $this->artisan('app:send-saving-reminders --force');

    Queue::assertPushed(SendSavingReminderJob::class);
});

/**
 * Before this was fixed, resolution happened outside the try/catch and handle() iterated
 * the groups unguarded, so a single row holding something Carbon cannot construct threw
 * all the way out of the command and nobody received reminders that hour. Etc/GMT+13
 * passes a naive fixed-offset check but exists in no tzdb, which is exactly how such a
 * row could be stored in the first place.
 */
test('one unusable timezone cannot stop reminders for everyone else', function () {
    Queue::fake();

    savingForStoredTimezone('Etc/GMT+13');
    savingForStoredTimezone('Europe/Paris');

    $this->artisan('app:send-saving-reminders --force')->assertSuccessful();

    Queue::assertPushed(SendSavingReminderJob::class, 2);
});

test('a timezone that exists in no tzdb falls back to UTC and still sends', function () {
    Queue::fake();

    savingForStoredTimezone('Etc/GMT+13');

    $this->artisan('app:send-saving-reminders --force')
        ->expectsOutputToContain('Falling back to UTC');

    Queue::assertPushed(SendSavingReminderJob::class);
});

/**
 * The tests below run without --force and with test mode off, because both bypass the
 * 9am gate and a test using either passes whether or not the day is chosen correctly.
 *
 * 30 August 2026 is before Sydney's DST start (4 October), so Sydney is UTC+10 and
 * 23:00 UTC on the 30th is 9am on the 31st there. Before #480 the command looked for
 * savings dated 30 August at that moment, and the 31 August reminder went out a day late.
 *
 * The old code took its date from config('app.timezone'), which is UTC in production but
 * Europe/Istanbul in the test environment, where 23:00 UTC is already the 31st. The Sydney
 * case therefore passes on the old code here. Kiritimati (UTC+14) reaches 9am at 19:00
 * UTC, still the 30th in both UTC and Istanbul, so the tests using it fail on the old code
 * whichever of the two the suite runs in.
 */
test('a user far ahead of UTC gets the reminder at 9am on their own due date', function () {
    Queue::fake();
    config(['app.reminders_test_mode' => false]);
    Carbon::setTestNow(Carbon::parse('2026-08-30 23:00:00', 'UTC'));

    savingForStoredTimezone('Australia/Sydney', '2026-08-31');

    $this->artisan('app:send-saving-reminders')->assertSuccessful();

    Queue::assertPushed(SendSavingReminderJob::class, 1);
});

test('a user at UTC+14 gets the reminder at 9am on their own due date', function () {
    Queue::fake();
    config(['app.reminders_test_mode' => false]);
    Carbon::setTestNow(Carbon::parse('2026-08-30 19:00:00', 'UTC'));

    savingForStoredTimezone('Pacific/Kiritimati', '2026-08-31');

    $this->artisan('app:send-saving-reminders')->assertSuccessful();

    Queue::assertPushed(SendSavingReminderJob::class, 1);
});

test('a user far ahead of UTC gets nothing before 9am on their due date', function () {
    Queue::fake();
    config(['app.reminders_test_mode' => false]);
    Carbon::setTestNow(Carbon::parse('2026-08-30 22:00:00', 'UTC'));

    savingForStoredTimezone('Australia/Sydney', '2026-08-31');

    $this->artisan('app:send-saving-reminders')->assertSuccessful();

    Queue::assertNothingPushed();
});

/**
 * The case that rules out widening the UTC window alone: at 13:00 UTC on 31 August it is
 * 9am in New York, and a window spanning 31 August and 1 September would send both.
 */
test('a user behind UTC gets only the saving due on their local date, not tomorrow\'s', function () {
    Queue::fake();
    config(['app.reminders_test_mode' => false]);
    Carbon::setTestNow(Carbon::parse('2026-08-31 13:00:00', 'UTC'));

    $dueToday = savingForStoredTimezone('America/New_York', '2026-08-31');
    $dueTomorrow = savingForStoredTimezone('America/New_York', '2026-09-01');

    $this->artisan('app:send-saving-reminders')->assertSuccessful();

    Queue::assertPushed(SendSavingReminderJob::class, 1);
    expect(json_decode($dueToday->fresh()->notification_statuses, true)['email']['processing'] ?? false)->toBeTrue()
        ->and(json_decode($dueTomorrow->fresh()->notification_statuses, true)['email']['processing'] ?? false)->toBeFalse();
});

test('a failed reminder dated UTC tomorrow is retried for a user ahead of UTC', function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-08-30 19:00:00', 'UTC'));

    $saving = savingForStoredTimezone('Pacific/Kiritimati', '2026-08-31');
    $saving->forceFill([
        'notification_statuses' => json_encode(['email' => ['sent' => false, 'sent_at' => null]]),
        'notification_attempts' => json_encode(['email' => 1, 'sms' => 0, 'push' => 0]),
    ])->save();

    $this->artisan('app:retry-failed-reminders')->assertSuccessful();

    Queue::assertPushed(SendSavingReminderJob::class, 1);
});

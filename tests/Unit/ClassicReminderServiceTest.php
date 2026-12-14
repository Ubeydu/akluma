<?php

namespace Tests\Unit;

use App\Models\PiggyBank;
use App\Models\User;
use App\Services\ClassicReminderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * The one occurrence function of the classic savings reminder (#680), which the reminder
 * command and the saving load meter (#722) both read.
 */

function classicRule(string $frequency, int $day, string $changedAtUtc = '2026-01-01 12:00', string $timezone = 'UTC'): PiggyBank
{
    return PiggyBank::factory()
        ->for(User::factory()->create(['timezone' => $timezone]))
        ->classic()
        ->withClassicReminder('50.00', $frequency, $day)
        ->create(['classic_reminder_changed_at' => Carbon::parse($changedAtUtc, 'UTC')])
        ->fresh();
}

function ruleDates(PiggyBank $piggyBank, string $from, string $to): array
{
    return app(ClassicReminderService::class)->occurrencesBetween($piggyBank, Carbon::parse($from), Carbon::parse($to));
}

test('a weekly rule falls on every matching weekday in the range', function () {
    $friday = classicRule('weeks', 5);

    expect(ruleDates($friday, '2026-10-01', '2026-10-31'))
        ->toBe(['2026-10-02', '2026-10-09', '2026-10-16', '2026-10-23', '2026-10-30']);
});

test('the range is inclusive at both ends', function () {
    $friday = classicRule('weeks', 5);

    expect(ruleDates($friday, '2026-10-02', '2026-10-09'))->toBe(['2026-10-02', '2026-10-09']);
});

test('the 31st falls on the last day of shorter months and recovers', function () {
    $lastDay = classicRule('months', 31);

    expect(ruleDates($lastDay, '2026-11-01', '2027-04-30'))
        ->toBe(['2026-11-30', '2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30']);
});

test('the 31st falls on 29 February in a leap year', function () {
    $lastDay = classicRule('months', 31);

    expect(ruleDates($lastDay, '2028-02-01', '2028-03-31'))->toBe(['2028-02-29', '2028-03-31']);
});

test('the 30th falls on the last day of February and returns to the 30th', function () {
    $thirtieth = classicRule('months', 30);

    expect(ruleDates($thirtieth, '2027-02-01', '2027-03-31'))->toBe(['2027-02-28', '2027-03-30'])
        ->and(ruleDates($thirtieth, '2028-02-01', '2028-02-29'))->toBe(['2028-02-29']);
});

test('a rule changed on its own matching day does not fall that day', function () {
    $friday = classicRule('weeks', 5, changedAtUtc: '2026-10-16 08:00');
    $service = app(ClassicReminderService::class);

    expect($service->isDueOn($friday, '2026-10-16'))->toBeFalse()
        ->and($service->isDueOn($friday, '2026-10-23'))->toBeTrue()
        ->and(ruleDates($friday, '2026-10-01', '2026-10-31'))->toBe(['2026-10-23', '2026-10-30']);
});

test('a range wholly before the rule was saved is empty', function () {
    $friday = classicRule('weeks', 5, changedAtUtc: '2026-10-16 08:00');

    expect(ruleDates($friday, '2026-09-01', '2026-10-16'))->toBe([]);
});

test('the day the rule was saved is the owner\'s local date', function () {
    // 23:30 UTC on Thursday 15 October is already Friday 16 October in Kiritimati (UTC+14)
    $ahead = classicRule('weeks', 5, changedAtUtc: '2026-10-15 23:30', timezone: 'Pacific/Kiritimati');
    $utc = classicRule('weeks', 5, changedAtUtc: '2026-10-15 23:30');

    expect(ruleDates($ahead, '2026-10-16', '2026-10-23'))->toBe(['2026-10-23'])
        ->and(ruleDates($utc, '2026-10-16', '2026-10-23'))->toBe(['2026-10-16', '2026-10-23']);
});

test('isDueOn is false on a day the rule does not fall on', function () {
    $friday = classicRule('weeks', 5);

    expect(app(ClassicReminderService::class)->isDueOn($friday, '2026-10-15'))->toBeFalse();
});

test('a switched-off rule still has its dates, for the caller to drop', function () {
    $friday = classicRule('weeks', 5);
    $friday->update(['classic_reminder_enabled' => false]);

    expect(ruleDates($friday, '2026-10-16', '2026-10-16'))->toBe(['2026-10-16']);
});

test('an incomplete rule has no dates', function (array $attributes) {
    $piggyBank = classicRule('weeks', 5);
    $piggyBank->update($attributes);

    expect(ruleDates($piggyBank, '2026-10-01', '2026-10-31'))->toBe([]);
})->with([
    'no rhythm' => [['classic_reminder_frequency' => null]],
    'no weekday' => [['reminder_weekday' => null]],
    'monthly with only a weekday' => [['classic_reminder_frequency' => 'months']],
    'never saved' => [['classic_reminder_changed_at' => null]],
]);

test('nextReminderOn gives the next matching day from the owner\'s today, or null when off', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-12 08:00:00', 'UTC'));
    $friday = classicRule('weeks', 5, timezone: 'Europe/Paris');
    $service = app(ClassicReminderService::class);

    expect($service->nextReminderOn($friday)->toDateString())->toBe('2026-10-16');

    $friday->update(['classic_reminder_enabled' => false]);

    expect($service->nextReminderOn($friday))->toBeNull();
});

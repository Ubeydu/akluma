<?php

use App\Models\User;
use App\Services\SavingDayService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

afterEach(function () {
    Carbon::setTestNow();
});

function savingDayService(): SavingDayService
{
    return app(SavingDayService::class);
}

test('a signed-in saver east of UTC is already on tomorrow\'s date', function () {
    // 22:00 UTC on 8 October is 01:00 on 9 October in Istanbul.
    Carbon::setTestNow(Carbon::parse('2026-10-08 22:00:00', 'UTC'));
    $this->actingAs(User::factory()->create(['timezone' => 'Europe/Istanbul']));

    expect(savingDayService()->timezone())->toBe('Europe/Istanbul')
        ->and(savingDayService()->today()->toDateString())->toBe('2026-10-09');
});

test('a signed-in saver west of UTC is still on yesterday\'s date', function () {
    // 02:00 UTC on 9 October is 22:00 on 8 October in New York.
    Carbon::setTestNow(Carbon::parse('2026-10-09 02:00:00', 'UTC'));
    $this->actingAs(User::factory()->create(['timezone' => 'America/New_York']));

    expect(savingDayService()->today()->toDateString())->toBe('2026-10-08');
});

test('a signed-in saver\'s saved timezone wins over the browser timezone', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-08 22:00:00', 'UTC'));
    $this->actingAs(User::factory()->create(['timezone' => 'Europe/Istanbul']));

    savingDayService()->rememberBrowserTimezone('America/New_York');

    expect(savingDayService()->timezone())->toBe('Europe/Istanbul');
});

test('a signed-in saver with no saved timezone falls back to the browser timezone', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-08 22:00:00', 'UTC'));
    $user = User::factory()->create();
    // The User mutator never stores null, so only an older row can hold one.
    DB::table('users')->where('id', $user->id)->update(['timezone' => null]);
    $this->actingAs($user->fresh());

    savingDayService()->rememberBrowserTimezone('Pacific/Kiritimati');

    expect(savingDayService()->timezone())->toBe('Pacific/Kiritimati');
});

test('a guest uses the browser timezone the step 3 page sent', function () {
    // 20:00 UTC on 8 October is 10:00 on 9 October in Kiritimati (UTC+14).
    Carbon::setTestNow(Carbon::parse('2026-10-08 20:00:00', 'UTC'));

    savingDayService()->rememberBrowserTimezone('Pacific/Kiritimati');

    expect(session(SavingDayService::BROWSER_TIMEZONE_SESSION_KEY))->toBe('Pacific/Kiritimati')
        ->and(savingDayService()->today()->toDateString())->toBe('2026-10-09');
});

test('a browser timezone alias is stored in its canonical form', function () {
    savingDayService()->rememberBrowserTimezone('Asia/Calcutta');

    expect(session(SavingDayService::BROWSER_TIMEZONE_SESSION_KEY))->toBe('Asia/Kolkata');
});

test('an unresolvable browser timezone is not stored and the guest falls back to UTC', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-08 20:00:00', 'UTC'));

    savingDayService()->rememberBrowserTimezone('Not/A_Zone');

    expect(session()->has(SavingDayService::BROWSER_TIMEZONE_SESSION_KEY))->toBeFalse()
        ->and(savingDayService()->timezone())->toBe('UTC')
        ->and(savingDayService()->today()->toDateString())->toBe('2026-10-08');
});

test('an unresolvable browser timezone leaves an earlier good one in place', function () {
    savingDayService()->rememberBrowserTimezone('Europe/Paris');
    savingDayService()->rememberBrowserTimezone('');

    expect(session(SavingDayService::BROWSER_TIMEZONE_SESSION_KEY))->toBe('Europe/Paris');
});

test('a guest who sent nothing is on UTC', function () {
    expect(savingDayService()->timezone())->toBe('UTC');
});

test('tomorrow is the day after the saver\'s today east of UTC, as a plain app timezone date', function () {
    // 17:00 UTC on 17 October is 07:00 on 18 October in Kiritimati and still the 17th on the
    // UTC test clock, so only the saver's date gives the 19th.
    Carbon::setTestNow(Carbon::parse('2026-10-17 17:00:00', 'UTC'));

    savingDayService()->rememberBrowserTimezone('Pacific/Kiritimati');
    $tomorrow = savingDayService()->tomorrow();

    expect($tomorrow->toDateTimeString())->toBe('2026-10-19 00:00:00')
        ->and($tomorrow->getTimezone()->getName())->toBe(config('app.timezone'));
});

test('tomorrow is the day after the saver\'s today west of UTC', function () {
    // 10:00 UTC on 17 October is 23:00 on 16 October in Pago Pago (UTC-11) and 13:00 on the
    // 17th in Istanbul.
    Carbon::setTestNow(Carbon::parse('2026-10-17 10:00:00', 'UTC'));
    $this->actingAs(User::factory()->create(['timezone' => 'Pacific/Pago_Pago']));

    expect(savingDayService()->tomorrow()->toDateString())->toBe('2026-10-17');
});

test('names the weekdays by ISO number in the page language', function () {
    app()->setLocale('en');
    expect(savingDayService()->weekdayNames())->toBe([
        1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday',
    ]);

    app()->setLocale('tr');
    expect(savingDayService()->weekdayNames()[1])->toBe('Pazartesi');
});

test('the first saving date counts from the saver\'s today, not the UTC date', function () {
    // UTC is still on 8 October, Istanbul is on the 9th, so choosing the 9th means November.
    Carbon::setTestNow(Carbon::parse('2026-10-08 22:00:00', 'UTC'));
    $this->actingAs(User::factory()->create(['timezone' => 'Europe/Istanbul']));

    expect(savingDayService()->firstSavingDate('months', 9)->toDateString())->toBe('2026-11-09')
        ->and(savingDayService()->firstSavingDate('weeks', 5)->toDateString())->toBe('2026-10-16');
});

test('the first saving floor is tomorrow when no first saving date was set', function (?string $startDate) {
    Carbon::setTestNow(Carbon::parse('2026-10-22 10:00:00', 'UTC'));

    expect(savingDayService()->firstSavingFloor($startDate)->toDateTimeString())->toBe('2026-10-23 00:00:00');
})->with(['null' => null, 'empty' => '']);

test('the first saving floor is the first saving date when it is today or later', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-22 10:00:00', 'UTC'));

    expect(savingDayService()->firstSavingFloor('2027-03-01')->toDateTimeString())->toBe('2027-03-01 00:00:00')
        ->and(savingDayService()->firstSavingFloor('2026-10-23')->toDateTimeString())->toBe('2026-10-23 00:00:00')
        ->and(savingDayService()->firstSavingFloor('2026-10-22')->toDateTimeString())->toBe('2026-10-22 00:00:00');
});

test('today\'s date is the saver\'s, as a plain app timezone midnight', function () {
    // UTC is still on 22 October, Istanbul is on the 23rd.
    Carbon::setTestNow(Carbon::parse('2026-10-22 22:00:00', 'UTC'));
    $this->actingAs(User::factory()->create(['timezone' => 'Europe/Istanbul']));

    $today = savingDayService()->todayDate();

    expect($today->toDateTimeString())->toBe('2026-10-23 00:00:00')
        ->and($today->getTimezone()->getName())->toBe(config('app.timezone'))
        ->and(savingDayService()->firstSavingFloor('2026-10-23')->toDateString())->toBe('2026-10-23');
});

test('a first saving date that has passed clamps to the saver\'s today', function () {
    // Istanbul is already on 23 October, the day the draft is resumed (#962).
    Carbon::setTestNow(Carbon::parse('2026-10-22 22:00:00', 'UTC'));
    $this->actingAs(User::factory()->create(['timezone' => 'Europe/Istanbul']));

    expect(savingDayService()->firstSavingFloor('2026-10-20')->toDateString())->toBe('2026-10-23')
        ->and(savingDayService()->firstSavingFloor('2026-10-22')->toDateString())->toBe('2026-10-23');
});

test('with a floor, the first saving is the first chosen day on or after it', function (string $period, int $day, string $floor, string $expected) {
    Carbon::setTestNow(Carbon::parse('2026-10-22 10:00:00', 'UTC'));

    $floorDate = savingDayService()->firstSavingFloor($floor);

    expect(savingDayService()->firstSavingDate($period, $day, $floorDate)->toDateString())->toBe($expected);
})->with([
    'day 31 in a 31-day month' => ['months', 31, '2027-01-31', '2027-01-31'],
    'day 31 in a 30-day month' => ['months', 31, '2026-11-30', '2026-11-30'],
    'day 1 on the 1st' => ['months', 1, '2026-11-01', '2026-11-01'],
    'day 1 the day after the 1st' => ['months', 1, '2026-11-02', '2026-12-01'],
    'Friday on a Friday' => ['weeks', 5, '2026-11-06', '2026-11-06'],
    'Monday after a Friday' => ['weeks', 1, '2026-11-06', '2026-11-09'],
    'today\'s weekday with a today floor' => ['weeks', 4, '2026-10-22', '2026-10-22'],
    'today\'s day of the month with a today floor' => ['months', 22, '2026-10-22', '2026-10-22'],
]);

test('the picker hint names a first saving date that is still ahead', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-22 10:00:00', 'UTC'));
    app()->setLocale('en');

    expect(savingDayService()->pickerHint('2027-03-01'))->toBe('Optional. With no preference, your first saving is on Mon, Mar 1, 2027.');

    app()->setLocale('fr');

    expect(savingDayService()->pickerHint('2027-03-01'))->toBe('Facultatif. Sans préférence, votre premier versement est le lun., 1 mars 2027.');
});

test('the picker hint says today when the first saving date is the saver\'s today', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-22 10:00:00', 'UTC'));
    app()->setLocale('en');

    expect(savingDayService()->pickerHint('2026-10-22'))->toBe('Optional. With no preference, your first saving is today.')
        ->and(savingDayService()->pickerHint('2026-10-01'))->toBe('Optional. With no preference, your first saving is today.');

    app()->setLocale('tr');

    expect(savingDayService()->pickerHint('2026-10-22'))->toBe('İsteğe bağlı. Tercih yapmazsan ilk birikimin bugün olur.');
});

test('the picker hint says tomorrow when no first saving date is ahead', function (?string $startDate) {
    Carbon::setTestNow(Carbon::parse('2026-10-22 10:00:00', 'UTC'));
    app()->setLocale('en');

    expect(savingDayService()->pickerHint($startDate))->toBe('Optional. With no preference, your first saving is tomorrow.');
})->with(['none' => null, 'tomorrow' => '2026-10-23']);

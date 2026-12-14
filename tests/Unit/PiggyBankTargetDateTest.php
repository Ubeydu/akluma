<?php

namespace Tests\Unit;

use App\Models\PiggyBank;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The optional date a classic piggy bank aims for (#1104). The date is a calendar date, and
 * "days left" and "passed" are judged against the today of whoever is looking. The frozen
 * instant below is 30 June in Los Angeles and already 1 July in Auckland, so one stored date
 * gives two answers.
 */
beforeEach(function () {
    // 2027-06-30 22:00 UTC: 30 June 15:00 in Los Angeles, 1 July 10:00 in Auckland
    Carbon::setTestNow(Carbon::parse('2027-06-30 22:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function classicWithTargetDate(?string $date, string $type = 'classic'): PiggyBank
{
    $piggyBank = new PiggyBank;
    $piggyBank->type = $type;
    $piggyBank->classic_target_date = $date;

    return $piggyBank;
}

it('counts the days left in the viewer\'s timezone', function (string $date, ?string $timezone, ?int $expected) {
    expect(classicWithTargetDate($date)->targetDateDaysLeft($timezone))->toBe($expected);
})->with([
    'the day itself in Auckland' => ['2027-07-01', 'Pacific/Auckland', 0],
    'one day left in Los Angeles' => ['2027-07-01', 'America/Los_Angeles', 1],
    'ten days left in Auckland' => ['2027-07-11', 'Pacific/Auckland', 10],
    'eleven days left in Los Angeles' => ['2027-07-11', 'America/Los_Angeles', 11],
    'a year ahead in Auckland' => ['2028-07-01', 'Pacific/Auckland', 366],
    'passed in Auckland' => ['2027-06-30', 'Pacific/Auckland', null],
    'the day itself in Los Angeles' => ['2027-06-30', 'America/Los_Angeles', 0],
    'no timezone falls back to UTC' => ['2027-07-01', null, 1],
]);

it('says the date has passed only after the viewer\'s day is over', function (string $date, string $timezone, bool $expected) {
    expect(classicWithTargetDate($date)->targetDatePassed($timezone))->toBe($expected);
})->with([
    'yesterday in Auckland' => ['2027-06-30', 'Pacific/Auckland', true],
    'the same date is today in Los Angeles' => ['2027-06-30', 'America/Los_Angeles', false],
    'today in Auckland' => ['2027-07-01', 'Pacific/Auckland', false],
    'yesterday in Los Angeles' => ['2027-06-29', 'America/Los_Angeles', true],
]);

it('has no days left and nothing passed without a date', function () {
    $piggyBank = classicWithTargetDate(null);

    expect($piggyBank->hasTargetDate())->toBeFalse()
        ->and($piggyBank->targetDateDaysLeft('Pacific/Auckland'))->toBeNull()
        ->and($piggyBank->targetDatePassed('Pacific/Auckland'))->toBeFalse();
});

it('never reads the date on a scheduled piggy bank', function () {
    $piggyBank = classicWithTargetDate('2027-06-01', 'scheduled');

    expect($piggyBank->hasTargetDate())->toBeFalse()
        ->and($piggyBank->targetDateDaysLeft('UTC'))->toBeNull()
        ->and($piggyBank->targetDatePassed('UTC'))->toBeFalse();
});

it('casts the date to a calendar date', function () {
    $piggyBank = classicWithTargetDate('2027-07-01');

    expect($piggyBank->hasTargetDate())->toBeTrue()
        ->and($piggyBank->classic_target_date->toDateString())->toBe('2027-07-01');
});

it('accepts a date after today and at most ten years ahead', function (?string $date, bool $passes, ?string $messageKey) {
    // The today of someone in Auckland at the frozen instant: 1 July 2027
    $today = Carbon::now('Pacific/Auckland');
    [$rules, $messages] = PiggyBank::classicTargetDateValidation($today);

    $validator = Validator::make(['classic_target_date' => $date], ['classic_target_date' => $rules], $messages);

    expect($validator->passes())->toBe($passes);

    if ($messageKey !== null) {
        expect($validator->errors()->first('classic_target_date'))->toBe(__($messageKey));
    }
})->with([
    'empty' => [null, true, null],
    'tomorrow' => ['2027-07-02', true, null],
    'ten years ahead to the day' => ['2037-07-01', true, null],
    'today' => ['2027-07-01', false, 'classic_target_date_after_today'],
    'yesterday, which is still today in Los Angeles' => ['2027-06-30', false, 'classic_target_date_after_today'],
    'ten years and a day' => ['2037-07-02', false, 'classic_target_date_too_far'],
    'not a date' => ['next summer', false, 'classic_target_date_after_today'],
    'another format' => ['01/08/2027', false, 'classic_target_date_after_today'],
]);

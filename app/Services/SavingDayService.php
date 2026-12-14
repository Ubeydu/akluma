<?php

namespace App\Services;

use App\Helpers\ScheduleDateHelper;
use App\Helpers\TimezoneHelper;
use Carbon\Carbon;

/**
 * The saver's "today" while creating a scheduled piggy bank, the first saving date for a
 * saving day they chose on step 3 (#233), and the saver's tomorrow, where a schedule
 * without a chosen day starts (#750).
 *
 * The timezone is, in order: the signed-in saver's saved timezone, because the reminder
 * emails use it; the browser timezone the step 3 page sent, which is how a guest gets one;
 * UTC. The browser timezone is kept in the session because the summary pages are plain
 * page loads that send nothing from the browser, and without it a guest's summary could
 * start the schedule a day apart from what step 3 showed.
 */
class SavingDayService
{
    public const BROWSER_TIMEZONE_SESSION_KEY = 'saving_day_browser_timezone';

    /**
     * Keep the browser timezone a step 3 request sent, normalised, for the summary page.
     *
     * A value TimezoneHelper cannot resolve is ignored and leaves any earlier one in place.
     */
    public function rememberBrowserTimezone(?string $timezone): void
    {
        $normalized = TimezoneHelper::normalize($timezone);

        if ($normalized !== null) {
            session()->put(self::BROWSER_TIMEZONE_SESSION_KEY, $normalized);
        }
    }

    /**
     * The timezone that decides which day it is for the saver.
     */
    public function timezone(): string
    {
        foreach ([auth()->user()?->timezone, session(self::BROWSER_TIMEZONE_SESSION_KEY)] as $candidate) {
            $normalized = TimezoneHelper::normalize($candidate);

            if ($normalized !== null) {
                return $normalized;
            }
        }

        return 'UTC';
    }

    /**
     * The current moment in the saver's timezone, through TimezoneHelper::localNow() so
     * that Carbon::setTestNow() applies.
     */
    public function today(): Carbon
    {
        return TimezoneHelper::localNow($this->timezone());
    }

    /**
     * The saver's today as a plain date at midnight in the app timezone. Only the date is
     * taken from the saver's timezone: a date carrying that zone would compare a day off
     * against the app timezone dates the summary pages build.
     */
    public function todayDate(): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $this->today()->toDateString())->startOfDay();
    }

    /**
     * The saver's tomorrow, built like todayDate(), where a new schedule starts when no
     * saving day was chosen (#750).
     */
    public function tomorrow(): Carbon
    {
        return $this->todayDate()->addDay();
    }

    /**
     * The earliest date a new schedule may start: the saver's first saving date from step 1
     * (#887), which may be the saver's today (#962), or the saver's tomorrow when none was
     * set. A date that has passed, in a draft resumed on a later day, becomes the saver's
     * today, the day they came back to it (owner, 2026-11-06). The date is built like
     * todayDate(), as a plain app timezone midnight.
     */
    public function firstSavingFloor(?string $startDate): Carbon
    {
        if ($startDate === null || $startDate === '') {
            return $this->tomorrow();
        }

        $start = Carbon::createFromFormat('Y-m-d', $startDate)->startOfDay();
        $today = $this->todayDate();

        return $start->greaterThanOrEqualTo($today) ? $start : $today;
    }

    /**
     * The hint under the step 3 saving day picker. With a first saving date from step 1 that
     * is still ahead it names that date in the step 3 cards' format (#887), and with one that
     * is the saver's today it says so (#962); otherwise it is the plain "first saving is
     * tomorrow" hint.
     */
    public function pickerHint(?string $startDate): string
    {
        $floor = $this->firstSavingFloor($startDate);

        if ($floor->equalTo($this->tomorrow())) {
            return __('saving_day_picker_hint');
        }

        if ($floor->equalTo($this->todayDate())) {
            return __('saving_day_picker_hint_today');
        }

        return __('saving_day_picker_hint_with_date', [
            'date' => $floor->copy()->locale(app()->getLocale())->isoFormat('ddd, ll'),
        ]);
    }

    /**
     * The ISO weekdays with Carbon's own names in the page language, for the weekly picker.
     * 1 to 7 January 2024 run Monday to Sunday.
     *
     * @return array<int, string>
     */
    public function weekdayNames(): array
    {
        return collect(range(1, 7))
            ->mapWithKeys(fn (int $weekday) => [
                $weekday => Carbon::create(2024, 1, $weekday)->locale(app()->getLocale())->dayName,
            ])
            ->all();
    }

    /**
     * The first saving date for a chosen weekday (weeks) or day of the month (months):
     * the next time it comes round strictly after the saver's today, or on or after the
     * floor from firstSavingFloor() when one is given (#887).
     */
    public function firstSavingDate(string $periodType, int $chosenDay, ?Carbon $floor = null): Carbon
    {
        $after = $floor ? $floor->copy()->subDay() : $this->today();

        return ScheduleDateHelper::firstChosenDayAfter($after, $periodType, $chosenDay);
    }
}

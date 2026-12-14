<?php

namespace App\Helpers;

use Carbon\Carbon;
use InvalidArgumentException;

/**
 * Date arithmetic for saving schedules.
 *
 * Carbon's addMonth/addMonths/addYear/addYears overflow rather than clamp: one month
 * after 31 January is 3 March, not 28 February. Walking a monthly schedule with them
 * therefore drifts off the intended day, skips short months, and (when stepped from a
 * fixed base) can put two savings in the same month. This helper walks the MONTH and
 * places the day afterwards, so the anchor day survives short months and recovers.
 */
class ScheduleDateHelper
{
    public const PERIOD_TYPES = ['days', 'weeks', 'two_weeks', 'months', 'years'];

    /**
     * The date of the $step-th occurrence of a schedule that starts on $start.
     *
     * Step 0 is $start itself, unless an anchor day is given and $start is not on it.
     *
     * The anchor day is the day of month a months or years schedule returns to. It
     * defaults to $start->day, which is right whenever $start is the day the saver
     * chose. It has to be passed when $start is already clamped: a chosen 31st whose
     * first saving falls on 30 November would otherwise stay on the 30th for good.
     *
     * @param  Carbon  $start  First date of the schedule
     * @param  int  $step  Zero-based position in the schedule
     * @param  string  $periodType  One of days, weeks, two_weeks, months, years
     * @param  int|null  $anchorDay  Day of month for months and years, 1 to 31
     *
     * @throws InvalidArgumentException If the period type is not recognised
     */
    public static function occurrence(Carbon $start, int $step, string $periodType, ?int $anchorDay = null): Carbon
    {
        if (! in_array($periodType, self::PERIOD_TYPES, true)) {
            throw new InvalidArgumentException("Invalid period type: $periodType");
        }

        $anchorDay ??= $start->day;

        return match ($periodType) {
            'days' => $start->copy()->addDays($step),
            'weeks' => $start->copy()->addWeeks($step),
            'two_weeks' => $start->copy()->addWeeks($step * 2),
            'months' => self::dayInMonth($start->copy()->startOfMonth()->addMonths($step), $anchorDay),
            'years' => self::dayInMonth($start->copy()->startOfMonth()->addYears($step), $anchorDay),
        };
    }

    /**
     * The first saving date for a saving day the saver chose: the next time that day
     * comes round strictly after $today (#233).
     *
     * For weeks, $chosenDay is an ISO weekday (1 = Monday to 7 = Sunday), and today's own
     * weekday means a week from today. For months it is a day of the month (1 to 31),
     * placed with dayInMonth() so the 31st lands on the last day of a shorter month, and
     * today's own day means next month.
     *
     * Only $today's calendar date is read, so pass the saver's local today. The result is
     * that date's midnight in the application timezone, ready to compare with other
     * schedule dates.
     *
     * @param  Carbon  $today  The saver's today
     * @param  string  $periodType  weeks or months
     * @param  int  $chosenDay  ISO weekday for weeks, day of month for months
     *
     * @throws InvalidArgumentException If the period type or the day is out of range
     */
    public static function firstChosenDayAfter(Carbon $today, string $periodType, int $chosenDay): Carbon
    {
        $date = Carbon::createFromFormat('Y-m-d', $today->toDateString())->startOfDay();

        if ($periodType === 'weeks') {
            if ($chosenDay < 1 || $chosenDay > 7) {
                throw new InvalidArgumentException("Invalid weekday: $chosenDay");
            }

            $daysAhead = ($chosenDay - $date->isoWeekday() + 7) % 7;

            return $date->addDays($daysAhead === 0 ? 7 : $daysAhead);
        }

        if ($periodType === 'months') {
            if ($chosenDay < 1 || $chosenDay > 31) {
                throw new InvalidArgumentException("Invalid day of month: $chosenDay");
            }

            $thisMonth = self::dayInMonth($date->copy()->startOfMonth(), $chosenDay);

            return $thisMonth->greaterThan($date)
                ? $thisMonth
                : self::dayInMonth($date->copy()->startOfMonth()->addMonth(), $chosenDay);
        }

        throw new InvalidArgumentException("A saving day can only be chosen for weeks or months, not $periodType");
    }

    /**
     * How many occurrences of a schedule starting on $start fall on or before $last.
     *
     * Zero when $start itself is after $last. Dates are compared by calendar date only.
     *
     * @param  Carbon  $start  First date of the schedule
     * @param  Carbon  $last  Latest date an occurrence may fall on
     * @param  string  $periodType  One of days, weeks, months, years
     * @param  int|null  $anchorDay  As for occurrence()
     */
    public static function occurrencesThrough(Carbon $start, Carbon $last, string $periodType, ?int $anchorDay = null): int
    {
        $lastDate = $last->toDateString();
        $count = 0;

        while (self::occurrence($start, $count, $periodType, $anchorDay)->toDateString() <= $lastDate) {
            $count++;
        }

        return $count;
    }

    /**
     * The period a date belongs to, as a key two dates share exactly when they fall in the
     * same period: the date for days, the ISO week (Monday to Sunday) for weeks, the
     * calendar month for months and the calendar year for years.
     *
     * A two-week plan has no calendar unit, so its period is a pair of ISO weeks counted
     * from the week that holds $phaseAnchor, a saving date of the plan (#1092). The key is
     * the pair's index: 0 for the anchor's own pair, negative before it. A saving sits in
     * the first week of its pair.
     *
     * @param  Carbon|null  $phaseAnchor  A saving date of the plan, needed for two_weeks only
     *
     * @throws InvalidArgumentException If the period type is not recognised, or two_weeks has no anchor
     */
    public static function periodKey(Carbon $date, string $periodType, ?Carbon $phaseAnchor = null): string
    {
        return match ($periodType) {
            'days' => $date->format('Y-m-d'),
            'weeks' => $date->format('o-W'),
            'two_weeks' => (string) floor(self::weeksFromAnchor($date, $phaseAnchor) / 2),
            'months' => $date->format('Y-m'),
            'years' => $date->format('Y'),
            default => throw new InvalidArgumentException("Invalid period type: $periodType"),
        };
    }

    /**
     * $count saving dates on the saver's day, strictly after $today, one per period, leaving
     * out every period whose key is in $blockedPeriods (#635).
     *
     * The day is an ISO weekday (1 = Monday to 7 = Sunday) for weeks and a day of the month
     * for months and years, carried as an integer so a 31st clamps in short months and
     * recovers afterwards. Years also take the month. Days take neither: a daily plan starts
     * the day after $today.
     *
     * A two-week plan takes an ISO weekday and $phaseAnchor, a saving date of the plan. Its
     * first date is that weekday in the first week of a two-week period (see periodKey()),
     * and the later ones follow 14 days apart, so the plan stays on its own alternate weeks.
     *
     * Only $today's calendar date is read, so pass the saver's local today. The dates are
     * midnights in the application timezone, like firstChosenDayAfter()'s.
     *
     * @param  Carbon  $today  The saver's today
     * @param  int  $count  How many dates to return
     * @param  string  $periodType  One of days, weeks, two_weeks, months, years
     * @param  int|null  $day  ISO weekday for weeks and two_weeks, day of month for months and years
     * @param  int|null  $month  Month of the year, 1 to 12, for years
     * @param  array<int, string>  $blockedPeriods  periodKey() values that already hold a saving
     * @param  Carbon|null  $phaseAnchor  A saving date of the plan, needed for two_weeks only
     * @return array<int, Carbon>
     *
     * @throws InvalidArgumentException If the period type, the day, the month or the anchor is missing or out of range
     */
    public static function datesAfter(
        Carbon $today,
        int $count,
        string $periodType,
        ?int $day = null,
        ?int $month = null,
        array $blockedPeriods = [],
        ?Carbon $phaseAnchor = null
    ): array {
        if (! in_array($periodType, self::PERIOD_TYPES, true)) {
            throw new InvalidArgumentException("Invalid period type: $periodType");
        }

        if ($periodType !== 'days' && $day === null) {
            throw new InvalidArgumentException("A $periodType schedule needs a day");
        }

        $todayDate = Carbon::createFromFormat('Y-m-d', $today->toDateString())->startOfDay();

        $first = match ($periodType) {
            'days' => $todayDate->copy()->addDay(),
            'weeks', 'months' => self::firstChosenDayAfter($todayDate, $periodType, $day),
            'two_weeks' => self::firstTwoWeekDayAfter($todayDate, $day, $phaseAnchor),
            'years' => self::firstYearlyDayAfter($todayDate, $month, $day),
        };

        $blocked = array_flip($blockedPeriods);
        $dates = [];

        for ($step = 0; count($dates) < $count; $step++) {
            $date = self::occurrence($first, $step, $periodType, in_array($periodType, ['weeks', 'two_weeks'], true) ? null : $day);

            if (! isset($blocked[self::periodKey($date, $periodType, $phaseAnchor)])) {
                $dates[] = $date;
            }
        }

        return $dates;
    }

    /**
     * The next $weekday strictly after $today that falls in the first week of a two-week
     * period counted from $phaseAnchor's week.
     *
     * @throws InvalidArgumentException If the weekday is out of range or the anchor is missing
     */
    private static function firstTwoWeekDayAfter(Carbon $today, int $weekday, ?Carbon $phaseAnchor): Carbon
    {
        $first = self::firstChosenDayAfter($today, 'weeks', $weekday);

        return self::weeksFromAnchor($first, $phaseAnchor) % 2 === 0 ? $first : $first->addWeek();
    }

    /**
     * How many ISO weeks $date's week lies after the week of $phaseAnchor, negative before it.
     * Only calendar dates are read.
     *
     * @throws InvalidArgumentException If the anchor is missing
     */
    private static function weeksFromAnchor(Carbon $date, ?Carbon $phaseAnchor): int
    {
        if ($phaseAnchor === null) {
            throw new InvalidArgumentException('A two_weeks schedule needs a phase anchor');
        }

        $monday = fn (Carbon $day): Carbon => Carbon::createFromFormat('Y-m-d', $day->toDateString(), 'UTC')
            ->startOfDay()
            ->subDays($day->isoWeekday() - 1);

        return (int) round($monday($phaseAnchor)->diffInDays($monday($date)) / 7);
    }

    /**
     * The next $month/$day strictly after $today, clamped in a short February.
     *
     * @throws InvalidArgumentException If the month or the day is missing or out of range
     */
    private static function firstYearlyDayAfter(Carbon $today, ?int $month, int $day): Carbon
    {
        if ($month === null || $month < 1 || $month > 12) {
            throw new InvalidArgumentException('Invalid month: '.var_export($month, true));
        }

        if ($day < 1 || $day > 31) {
            throw new InvalidArgumentException("Invalid day of month: $day");
        }

        $thisYear = self::dayInMonth($today->copy()->setDate($today->year, $month, 1), $day);

        return $thisYear->greaterThan($today)
            ? $thisYear
            : self::dayInMonth($today->copy()->setDate($today->year + 1, $month, 1), $day);
    }

    /**
     * Place a day of month inside $month, clamping to the last day of short months.
     *
     * $month must be the first of its month, which is what keeps the addMonths() walk in
     * occurrence() free of overflow: day 1 exists in every month.
     */
    public static function dayInMonth(Carbon $month, int $dayOfMonth): Carbon
    {
        return $month->copy()->day(min($dayOfMonth, $month->daysInMonth));
    }
}

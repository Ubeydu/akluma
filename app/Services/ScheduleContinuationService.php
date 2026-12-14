<?php

namespace App\Services;

use App\Helpers\ScheduleDateHelper;
use App\Helpers\TimezoneHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * Where the unpaid savings of an existing scheduled piggy bank go when a recalculation
 * replaces them or a resume moves them (#635).
 *
 * The dates fall on the saver's day, strictly after the saver's local today (or on or after
 * the earliest pending saving when it is still ahead, #887), and skip every
 * period that already holds an active saved or skipped saving, so no period ever holds two.
 * The saver's day is read from the pending savings themselves, never from the reminder-day
 * columns: those are only written by the reminder-day change, which moves the rows too.
 *
 * Nothing is written here, so a preview can show the dates without changing anything (#573).
 */
class ScheduleContinuationService
{
    /**
     * $count dates for the piggy bank's unpaid savings, in date order.
     *
     * Call it before the pending savings are archived or moved: the saver's day is read
     * from them.
     *
     * @return array<int, Carbon>
     *
     * @throws InvalidArgumentException If a weekly, monthly or yearly plan has no pending saving
     */
    public function dates(PiggyBank $piggyBank, int $count): array
    {
        $periodType = $piggyBank->selected_frequency;
        $savings = $piggyBank->scheduledSavings()->active()->get();

        $pendingDates = $savings
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->map(fn (ScheduledSaving $saving) => $saving->saving_date)
            ->values()
            ->all();

        [$day, $month] = $this->savingDay($pendingDates, $periodType);

        $phaseAnchor = $periodType === 'two_weeks' ? collect($pendingDates)->max() : null;

        $blockedPeriods = $savings
            ->whereIn('status', [ScheduledSaving::STATUS_SAVED, ScheduledSaving::STATUS_SKIPPED])
            ->map(fn (ScheduledSaving $saving) => ScheduleDateHelper::periodKey($saving->saving_date, $periodType, $phaseAnchor))
            ->unique()
            ->values()
            ->all();

        $today = TimezoneHelper::localNow($piggyBank->user?->timezone);

        // A first saving dated its creation day (#962) is the only pending row that can be
        // flagged and dated today, so only a plan on its first day keeps today.
        $keepsToday = $savings
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->contains(fn (ScheduledSaving $saving) => $saving->skip_reminder && $saving->saving_date->toDateString() === $today->toDateString());

        return ScheduleDateHelper::datesAfter(
            $this->startAfter($pendingDates, $today, $keepsToday),
            $count,
            $periodType,
            $day,
            $month,
            $blockedPeriods,
            $phaseAnchor
        );
    }

    /**
     * The day the new dates come strictly after: the saver's today, or the day before the
     * earliest pending saving when that saving is still after today. A plan whose first
     * saving date from step 1 is still ahead (#887) then keeps its start instead of being
     * pulled back to tomorrow. In a running or overdue plan the earliest pending saving is
     * within one period of today or already due, so its dates do not change.
     *
     * On a plan's first day, when its first saving is today and has no reminder (#962), the
     * dates come after yesterday, so a recalculation or a resume keeps today.
     *
     * @param  array<int, Carbon>  $pendingDates
     */
    private function startAfter(array $pendingDates, Carbon $today, bool $keepsToday = false): Carbon
    {
        if ($keepsToday) {
            return $today->copy()->subDay();
        }

        if ($pendingDates === []) {
            return $today;
        }

        $earliest = collect($pendingDates)->min()->copy()->startOfDay();

        return $earliest->toDateString() > $today->toDateString() ? $earliest->subDay() : $today;
    }

    /**
     * The saver's day, read from the latest pending saving, which carries the saver's most
     * recent choice: a reminder-day change leaves a saving whose new day has already passed
     * this month on the old day, but moves every later one.
     *
     * Weeks and two-week plans give its ISO weekday and days give nothing. Months and years give its day of the
     * month, and years its month as well. A latest saving on the last day of a month shorter
     * than 31 days may be a clamped later day (a 31st shows as 30 April), so the earlier
     * pending savings are searched, latest first, for one on that day or later that settles
     * it: one before its month's end, or on the end of a 31-day month. Without one, the
     * largest of those month-end days is taken.
     *
     * @param  array<int, Carbon>  $pendingDates
     * @return array{0: int|null, 1: int|null} The day, and the month for years
     *
     * @throws InvalidArgumentException If a weekly, monthly or yearly plan has no pending saving
     */
    public function savingDay(array $pendingDates, string $periodType): array
    {
        if ($periodType === 'days') {
            return [null, null];
        }

        if ($pendingDates === []) {
            throw new InvalidArgumentException("A $periodType plan with no pending saving has no saving day");
        }

        usort($pendingDates, fn (Carbon $a, Carbon $b) => $b->getTimestamp() <=> $a->getTimestamp());
        $latest = $pendingDates[0];

        if (in_array($periodType, ['weeks', 'two_weeks'], true)) {
            return [$latest->isoWeekday(), null];
        }

        $month = $periodType === 'years' ? $latest->month : null;

        if (! $this->mayBeClamped($latest)) {
            return [$latest->day, $month];
        }

        $day = $latest->day;

        foreach (array_slice($pendingDates, 1) as $earlier) {
            if ($earlier->day < $latest->day) {
                continue;
            }

            if (! $this->mayBeClamped($earlier)) {
                return [$earlier->day, $month];
            }

            $day = max($day, $earlier->day);
        }

        return [$day, $month];
    }

    /**
     * Whether a date sits on the last day of a month shorter than 31 days, where a later
     * chosen day would have been clamped to it.
     */
    private function mayBeClamped(Carbon $date): bool
    {
        return $date->day === $date->daysInMonth && $date->daysInMonth < 31;
    }
}

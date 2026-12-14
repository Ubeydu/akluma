<?php

namespace App\Services;

use App\Helpers\ScheduleDateHelper;
use App\Helpers\TimezoneHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Service for changing the day saving reminders fall on: the day of month on a monthly
 * schedule (#431), the weekday on a weekly one (#577).
 *
 * Every pending row keeps its own month or week and only its day moves. Amounts, row count,
 * saving numbers, spacing, saved rows, archived rows and every computed money column are
 * left alone. This is deliberately not routed through ScheduleRecalculationService, which
 * archives and regenerates rows and would surface a date change to the user as a changed
 * savings goal.
 */
class ReminderDayService
{
    public const MIN_DAY = 1;

    public const MAX_DAY = 31;

    public const MIN_WEEKDAY = 1;

    public const MAX_WEEKDAY = 7;

    /**
     * Move the piggy bank's pending savings onto the chosen day of month.
     *
     * @return int Number of scheduled savings whose date actually changed
     *
     * @throws InvalidArgumentException If the piggy bank or the chosen day is not eligible
     */
    public function updateReminderDay(PiggyBank $piggyBank, int $dayOfMonth): int
    {
        $this->validate($piggyBank, $dayOfMonth);

        return $this->moveSavings(
            $piggyBank,
            fn (Carbon $date) => ScheduleDateHelper::dayInMonth($date->copy()->startOfMonth(), $dayOfMonth),
            'reminder_day_of_month',
            $dayOfMonth
        );
    }

    /**
     * Move the piggy bank's pending savings onto the chosen ISO weekday, 1 = Monday to 7 = Sunday.
     *
     * The week is the ISO week, Monday to Sunday, whatever the page language: it is the week
     * ScheduleDateHelper::periodKey() blocks when a recalculation or a resume skips the
     * weeks already paid (#635), so a moved saving never leaves the week that holds it.
     *
     * @return int Number of scheduled savings whose date actually changed
     *
     * @throws InvalidArgumentException If the piggy bank or the chosen weekday is not eligible
     */
    public function updateReminderWeekday(PiggyBank $piggyBank, int $weekday): int
    {
        $this->validateWeekday($piggyBank, $weekday);

        return $this->moveSavings(
            $piggyBank,
            fn (Carbon $date) => $date->copy()->addDays($weekday - $date->isoWeekday()),
            'reminder_weekday',
            $weekday
        );
    }

    /**
     * @throws InvalidArgumentException If validation fails
     */
    public function validate(PiggyBank $piggyBank, int $dayOfMonth): void
    {
        if ($dayOfMonth < self::MIN_DAY || $dayOfMonth > self::MAX_DAY) {
            throw new InvalidArgumentException(__('Please choose a day between 1 and 31.'));
        }

        $this->validateSchedule($piggyBank, ['months']);
    }

    /**
     * @throws InvalidArgumentException If validation fails
     */
    public function validateWeekday(PiggyBank $piggyBank, int $weekday): void
    {
        if ($weekday < self::MIN_WEEKDAY || $weekday > self::MAX_WEEKDAY) {
            throw new InvalidArgumentException(__('Please choose a day of the week.'));
        }

        $this->validateSchedule($piggyBank, ['weeks', 'two_weeks']);
    }

    /**
     * @param  array<int, string>  $frequencies  The frequencies the chosen kind of day fits
     *
     * @throws InvalidArgumentException If the piggy bank is classic, not on one of $frequencies, or not active
     */
    private function validateSchedule(PiggyBank $piggyBank, array $frequencies): void
    {
        if ($piggyBank->isClassic()) {
            throw new InvalidArgumentException(__('Classic piggy banks do not have a saving schedule.'));
        }

        if (! in_array($piggyBank->selected_frequency, $frequencies, true)) {
            throw new InvalidArgumentException(__('You can only choose a reminder day on a weekly or monthly saving schedule.'));
        }

        if ($piggyBank->status !== 'active') {
            throw new InvalidArgumentException(__('You can only change the reminder day of an active piggy bank.'));
        }
    }

    /**
     * Give every pending saving the date $placeDay puts inside its own period, then store the
     * chosen day in $column.
     *
     * @param  Closure(Carbon): Carbon  $placeDay  The chosen day inside the given date's month or week
     * @param  'reminder_day_of_month'|'reminder_weekday'  $column
     * @return int Number of scheduled savings whose date actually changed
     *
     * @throws InvalidArgumentException If nothing is pending or a reminder is being sent
     */
    private function moveSavings(PiggyBank $piggyBank, Closure $placeDay, string $column, int $day): int
    {
        return DB::transaction(function () use ($piggyBank, $placeDay, $column, $day) {
            $pendingSavings = $piggyBank->scheduledSavings()
                ->where('status', ScheduledSaving::STATUS_PENDING)
                ->active()
                ->orderBy('saving_number')
                ->lockForUpdate()
                ->get();

            if ($pendingSavings->isEmpty()) {
                throw new InvalidArgumentException(__('There are no pending savings left to move.'));
            }

            // The reminder command decides "today" in the owner's timezone, so the rule
            // below must too, or it guards the wrong day (#577, #750).
            $today = TimezoneHelper::localNow($piggyBank->user?->timezone)->toDateString();

            /** @var array<int, array{0: ScheduledSaving, 1: Carbon}> $changes */
            $changes = [];

            foreach ($pendingSavings as $saving) {
                $newDate = $this->newDateFor($saving, $placeDay, $today);

                if ($newDate === null || $newDate->isSameDay($saving->saving_date)) {
                    continue;
                }

                if ($this->hasReminderInFlight($saving)) {
                    throw new InvalidArgumentException(__('A reminder for this piggy bank is being sent right now. Please try again in a few minutes.'));
                }

                $changes[] = [$saving, $newDate];
            }

            foreach ($changes as [$saving, $newDate]) {
                $saving->saving_date = $newDate;
                $saving->notification_statuses = null;
                $saving->notification_attempts = null;
                // A saving moved to a later day gets its reminder there (#962)
                $saving->skip_reminder = false;
                $saving->save();
            }

            $piggyBank->{$column} = $day;
            $piggyBank->save();

            Log::info('Reminder day updated', [
                'piggy_bank_id' => $piggyBank->id,
                $column => $day,
                'pending_count' => $pendingSavings->count(),
                'shifted_count' => count($changes),
            ]);

            return count($changes);
        });
    }

    /**
     * The date a pending saving should move to, or null when it must stay where it is.
     *
     * The chosen day is always placed inside the saving's OWN month or week, so a schedule
     * never changes shape: no period is skipped, none gains a second saving, and the
     * completion date moves by days rather than by months or weeks.
     *
     * A saving moves only when that date can still carry a reminder. SendSavingReminders
     * matches the owner's local today exactly and never looks back, so a date on or before
     * that day fires nothing whichever day it sits on. Leaving those savings untouched keeps
     * their original due date honest and preserves the notification history of reminders
     * that already went out, which moving them would wipe for no gain.
     *
     * @param  Closure(Carbon): Carbon  $placeDay
     * @param  string  $today  The owner's local today as Y-m-d
     */
    private function newDateFor(ScheduledSaving $saving, Closure $placeDay, string $today): ?Carbon
    {
        $candidate = $placeDay($saving->saving_date);

        return $candidate->toDateString() > $today ? $candidate : null;
    }

    /**
     * True when SendSavingReminders has already dispatched a reminder job for this row but
     * the job has not finished. Nulling notification tracking underneath a live job would
     * let it write sent=true onto the newly dated row, silencing it permanently.
     */
    private function hasReminderInFlight(ScheduledSaving $saving): bool
    {
        $statuses = json_decode($saving->notification_statuses ?? '', true);

        return is_array($statuses) && ($statuses['email']['processing'] ?? false);
    }
}

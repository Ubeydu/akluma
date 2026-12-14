<?php

namespace App\Services;

use App\Helpers\ScheduleDateHelper;
use App\Helpers\TimezoneHelper;
use App\Models\PiggyBank;
use Carbon\Carbon;

/**
 * The optional savings reminder of a classic piggy bank (#680): a fixed amount every week on
 * an ISO weekday, or every month on a day of the month (31 meaning the last day).
 *
 * occurrencesBetween() is the one place that says which dates a rule falls on. The reminder
 * command asks it about today and the saving load meter (#722) asks it about a month or a
 * year, so the two can never disagree about a date. Never add a second copy of this logic;
 * change this one.
 */
class ClassicReminderService
{
    public const FREQUENCIES = ['weeks', 'months'];

    /**
     * How many reminders in a row, with no money in or out, switch a rule off (#790).
     */
    public const QUIET_AFTER = ['weeks' => 12, 'months' => 6];

    /**
     * The piggy_banks columns a rule is stored in.
     */
    public const RULE_COLUMNS = [
        'classic_reminder_enabled',
        'classic_reminder_amount',
        'classic_reminder_frequency',
        'reminder_weekday',
        'reminder_day_of_month',
    ];

    public function __construct(private SavingDayService $savingDayService) {}

    /**
     * The first reminder date for every weekday and every day of the month, labelled in the
     * page language, for the "First email" line of the reminder fields.
     *
     * A rule saved now first falls on the next matching day after the saver's today, which
     * is what SavingDayService::firstSavingDate() returns, so the page and the command agree.
     *
     * @return array{weeks: array<int, string>, months: array<int, string>}
     */
    public function firstReminderDateLabels(): array
    {
        $label = fn (string $periodType, int $day) => $this->savingDayService
            ->firstSavingDate($periodType, $day)
            ->locale(app()->getLocale())
            ->translatedFormat(__('classic_reminder_date_format'));

        return [
            'weeks' => collect(range(1, 7))->mapWithKeys(fn (int $day) => [$day => $label('weeks', $day)])->all(),
            'months' => collect(range(1, 31))->mapWithKeys(fn (int $day) => [$day => $label('months', $day)])->all(),
        ];
    }

    /**
     * The local dates between $from and $to, both inclusive, on which the rule falls.
     *
     * Dates come back as Y-m-d strings in the owner's timezone. Only the calendar dates of
     * $from and $to are read. The list never holds a date on or before the local date of
     * classic_reminder_changed_at, so the first reminder is the next matching day after the
     * rule was saved, and a range wholly before that is empty.
     *
     * The switch and the target are ignored on purpose. Each caller applies them: the
     * command skips a switched-off rule, and #722 drops it and caps at the target itself.
     * An incomplete rule returns an empty list.
     *
     * @return array<int, string>
     */
    public function occurrencesBetween(PiggyBank $piggyBank, Carbon $from, Carbon $to): array
    {
        $frequency = $piggyBank->classic_reminder_frequency;
        $day = $this->ruleDay($piggyBank);

        if ($day === null || $piggyBank->classic_reminder_changed_at === null) {
            return [];
        }

        $toDate = $to->toDateString();
        $dayBeforeFrom = $from->copy()->subDay()->toDateString();
        $changedOn = $this->changedOnLocalDate($piggyBank);
        $after = max($dayBeforeFrom, $changedOn);

        $start = ScheduleDateHelper::firstChosenDayAfter(Carbon::parse($after), $frequency, $day);

        $dates = [];
        for ($step = 0; ($date = ScheduleDateHelper::occurrence($start, $step, $frequency, $day)->toDateString()) <= $toDate; $step++) {
            $dates[] = $date;
        }

        return $dates;
    }

    /**
     * The next local date a switched-on rule falls on, from the owner's today, or null when the
     * rule is off or incomplete. A rule falls at least once a month, so two months always hold
     * the next date.
     */
    public function nextReminderOn(PiggyBank $piggyBank): ?Carbon
    {
        if (! $piggyBank->classic_reminder_enabled) {
            return null;
        }

        $today = TimezoneHelper::localNow($piggyBank->user?->timezone);
        $next = $this->occurrencesBetween($piggyBank, $today, $today->copy()->addMonths(2))[0] ?? null;

        return $next === null ? null : Carbon::parse($next);
    }

    /**
     * The message shown when a classic piggy bank has just been created: it names the first
     * reminder date when a reminder is switched on, and is the plain message otherwise.
     *
     * Every creation exit uses it: the signed-in form and the three ways a guest's stashed
     * piggy bank is created after sign-up or login. Those pass the user's saved language as
     * $locale, so the date and the sentence come out in the same language.
     */
    public function createdMessage(PiggyBank $piggyBank, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $firstReminder = $this->nextReminderOn($piggyBank);

        if ($firstReminder === null) {
            return __('classic_piggy_bank_created_success', [], $locale);
        }

        return __('classic_piggy_bank_created_with_reminder', [
            'date' => $firstReminder->locale($locale)->translatedFormat(__('classic_reminder_date_format', [], $locale)),
        ], $locale);
    }

    /**
     * Whether the rule falls on $localDate (Y-m-d, in the owner's timezone).
     */
    public function isDueOn(PiggyBank $piggyBank, string $localDate): bool
    {
        $date = Carbon::parse($localDate);

        return $this->occurrencesBetween($piggyBank, $date, $date) !== [];
    }

    /**
     * Whether the rule has gone quiet (#790): its last QUIET_AFTER reminders were sent and no
     * money went in or out of the piggy bank after the first of them. The command switches
     * such a rule off instead of sending the reminder due on $dueOn.
     *
     * Only reminders that reached Postmark count, dated after the local date of
     * classic_reminder_changed_at (switching the rule on again moves it, so the count
     * restarts) and strictly before $dueOn, so a later pass on the day a reminder went out
     * never counts that reminder against itself. Any transaction counts as activity, whoever
     * made it.
     */
    public function hasGoneQuiet(PiggyBank $piggyBank, string $dueOn): bool
    {
        $needed = self::QUIET_AFTER[$piggyBank->classic_reminder_frequency] ?? null;

        if ($needed === null || $piggyBank->classic_reminder_changed_at === null) {
            return false;
        }

        $counted = $piggyBank->classicReminderSends()
            ->where('due_on', '>', $this->changedOnLocalDate($piggyBank))
            ->where('due_on', '<', $dueOn)
            ->orderByDesc('due_on')
            ->get()
            ->filter(fn ($send) => (bool) ($send->notification_statuses['email']['sent'] ?? false))
            ->take($needed);

        if ($counted->count() < $needed) {
            return false;
        }

        return ! $piggyBank->transactions()
            ->where('created_at', '>=', $counted->last()->created_at)
            ->exists();
    }

    /**
     * Write a validated rule onto a classic piggy bank, without saving it.
     *
     * $validated comes from PiggyBank::classicReminderValidation(). Without the switch key
     * nothing changes, which is how a disabled form (a done or cancelled piggy bank) leaves
     * the rule alone. The day goes into the column for the chosen rhythm and the other one
     * is cleared, as on scheduled piggy banks.
     *
     * classic_reminder_changed_at moves to now whenever the result is switched on and the
     * switch was off or any rule field changed, so the first reminder is the next matching
     * day after this save.
     *
     * A rule that would be on while the balance already meets the target is stored off
     * (#680 decision 3). Set any new target on the piggy bank before calling this, so the
     * check reads it.
     *
     * @param  array<string, mixed>  $validated
     * @return bool True when the rule was stored off because the target is already reached
     */
    public function applyRule(PiggyBank $piggyBank, array $validated): bool
    {
        if (! array_key_exists('classic_reminder_enabled', $validated)) {
            return false;
        }

        $wasEnabled = (bool) $piggyBank->getOriginal('classic_reminder_enabled');
        $frequency = $validated['classic_reminder_frequency'] ?? null;

        $piggyBank->classic_reminder_enabled = (bool) $validated['classic_reminder_enabled'];
        $piggyBank->classic_reminder_amount = $validated['classic_reminder_amount'] ?? null;
        $piggyBank->classic_reminder_frequency = $frequency;
        $piggyBank->reminder_weekday = $frequency === 'weeks' ? ($validated['classic_reminder_weekday'] ?? null) : null;
        $piggyBank->reminder_day_of_month = $frequency === 'months' ? ($validated['classic_reminder_day_of_month'] ?? null) : null;

        if (! $piggyBank->classic_reminder_enabled) {
            return false;
        }

        if ($piggyBank->hasReachedTarget()) {
            $piggyBank->classic_reminder_enabled = false;

            return true;
        }

        $ruleChanged = $piggyBank->isDirty(array_diff(self::RULE_COLUMNS, ['classic_reminder_enabled']));

        if (! $wasEnabled || $ruleChanged) {
            $piggyBank->classic_reminder_changed_at = now();
        }

        return false;
    }

    /**
     * The matching day for the rule's rhythm, or null when the rule is incomplete.
     */
    private function ruleDay(PiggyBank $piggyBank): ?int
    {
        return match ($piggyBank->classic_reminder_frequency) {
            'weeks' => $piggyBank->reminder_weekday,
            'months' => $piggyBank->reminder_day_of_month,
            default => null,
        };
    }

    /**
     * The calendar date, in the owner's timezone, on which the rule was last changed.
     */
    private function changedOnLocalDate(PiggyBank $piggyBank): string
    {
        $timezone = TimezoneHelper::normalizeOrUtc($piggyBank->user?->timezone);

        return $piggyBank->classic_reminder_changed_at->copy()->setTimezone($timezone)->toDateString();
    }
}

<?php

namespace App\Services;

use App\Enums\ReplanMode;
use App\Enums\ReplanOutcome;
use Brick\Money\Money;
use Carbon\Carbon;

/**
 * What a re-plan of a scheduled piggy bank would do (#573), as decided by
 * ScheduleRecalculationService::plan(). It holds everything the preview shows and
 * everything the write stores, so the two cannot differ.
 */
final readonly class ReplanPlan
{
    /**
     * @param  Money  $value  What the saver typed: the amount per saving or the goal, by $mode
     * @param  Money  $balance  What is saved when the plan was made
     * @param  Money|null  $oldUsualAmount  PiggyBank::usualSavingAmount() before the change
     * @param  Money|null  $newUsualAmount  The amount every new saving but the last has; null when the piggy bank completes
     * @param  InstalmentSplit|null  $split  How what is left is split; null when the piggy bank completes
     * @param  array<int, array{saving_number: int, amount: string, saving_date: string, skip_reminder: bool}>  $rows  The new savings, in date order
     * @param  array<int, int>  $archivedIds  The pending savings the new ones replace, in due-date order
     * @param  Carbon|null  $oldLastDate  The date of today's final saving
     * @param  Carbon|null  $newLastDate  The date of the new final saving; null when the piggy bank completes
     * @param  int  $pendingCount  Pending savings before the change
     * @param  int  $savedCount  Savings already saved, which no re-plan touches
     * @param  int  $overdueCount  Pending savings dated before the saver's today
     * @param  bool  $wasUneven  Whether the pending savings before the last one did not all have the same amount; the last is left out, as in PiggyBank::pendingSavingAmountRange()
     */
    public function __construct(
        public ReplanMode $mode,
        public Money $value,
        public ReplanOutcome $outcome,
        public Money $oldGoal,
        public Money $newGoal,
        public Money $balance,
        public ?Money $oldUsualAmount,
        public ?Money $newUsualAmount,
        public ?InstalmentSplit $split,
        public array $rows,
        public array $archivedIds,
        public ?Carbon $oldLastDate,
        public ?Carbon $newLastDate,
        public int $pendingCount,
        public int $savedCount,
        public int $overdueCount,
        public bool $wasUneven,
    ) {}

    /**
     * Whether the goal changes, which only a goal-mode plan can do.
     */
    public function changesGoal(): bool
    {
        return ! $this->newGoal->isEqualTo($this->oldGoal);
    }

    /**
     * Identifies the plan the saver saw. The write computes the plan again and compares.
     *
     * A marked or skipped saving changes the archived ids, a deposit or withdrawal changes
     * the balance and the amounts, and midnight in the saver's timezone changes the dates.
     * The balance is part of it so a plan that completes, which has no rows, also goes
     * stale when money moves.
     */
    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            'mode' => $this->mode->value,
            'value' => (string) $this->value->getAmount(),
            'outcome' => $this->outcome->value,
            'old_goal' => (string) $this->oldGoal->getAmount(),
            'new_goal' => (string) $this->newGoal->getAmount(),
            'balance' => (string) $this->balance->getAmount(),
            'archived_ids' => $this->archivedIds,
            'rows' => array_map(fn (array $row) => [$row['saving_date'], $row['amount']], $this->rows),
        ], JSON_THROW_ON_ERROR));
    }
}

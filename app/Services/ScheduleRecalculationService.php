<?php

namespace App\Services;

use App\Enums\GoalChangeReason;
use App\Enums\PiggyBankEventType;
use App\Enums\ReplanMode;
use App\Enums\ReplanOutcome;
use App\Exceptions\StalePlanException;
use App\Helpers\CurrencyHelper;
use App\Helpers\TimezoneHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Re-plans the saving schedule of a scheduled piggy bank for "Change Your Plan" (#573).
 *
 * plan() decides what a new amount per saving or a new goal would do and writes nothing;
 * apply() stores that plan, and only when it is still the plan the saver saw.
 */
class ScheduleRecalculationService
{
    public function __construct(
        private ScheduleContinuationService $continuationService,
        private ScheduledSavingMarkService $markService,
        private PiggyBankEventService $events,
    ) {}

    /**
     * What a re-plan would do, without writing anything (#573).
     *
     * This is the only place a new schedule is decided: the preview shows this plan and
     * apply() stores it. In amount mode the goal stays and what is left is split at the typed
     * amount. In goal mode the typed goal replaces the current one and what is left is split
     * at the usual amount (Decision 14); a goal at or below what is saved completes the piggy
     * bank instead. Every split is InstalmentSplit's, so the plan never overshoots the goal,
     * and the dates are ScheduleContinuationService's, read while the pending savings are
     * still in place.
     *
     * @param  string  $value  The typed amount per saving or goal, as a decimal string
     *
     * @throws InvalidArgumentException When the piggy bank is not an active scheduled one, the
     *                                  value is not positive, or a plan that needs dates has no pending saving
     */
    public function plan(PiggyBank $piggyBank, ReplanMode $mode, string $value): ReplanPlan
    {
        if ($piggyBank->status !== 'active' || $piggyBank->isClassic()) {
            throw new InvalidArgumentException(__('piggy_bank_not_active'));
        }

        $currency = $piggyBank->currency;
        $typed = CurrencyHelper::money($value, $currency);

        if (! $typed->isPositive()) {
            throw new InvalidArgumentException(__('New periodic amount must be greater than 0'));
        }

        $oldGoal = $this->money($piggyBank->current_goal, $currency);
        $balance = CurrencyHelper::money($piggyBank->ledgerBalance(), $currency);
        $newGoal = $mode === ReplanMode::Goal ? $typed : $oldGoal;

        $pending = $piggyBank->scheduledSavings()
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->active()
            ->orderBy('saving_date')
            ->orderBy('saving_number')
            ->get();

        $today = TimezoneHelper::localNow($piggyBank->user?->timezone)->toDateString();
        $usualAmount = $piggyBank->usualSavingAmount();

        $current = [
            'oldUsualAmount' => $usualAmount === null ? null : CurrencyHelper::money($usualAmount, $currency),
            'oldLastDate' => $pending->last()?->saving_date,
            'pendingCount' => $pending->count(),
            'savedCount' => $piggyBank->scheduledSavings()->where('status', ScheduledSaving::STATUS_SAVED)->active()->count(),
            'overdueCount' => $pending->filter(fn (ScheduledSaving $saving) => $saving->saving_date->toDateString() < $today)->count(),
            'wasUneven' => $pending->slice(0, -1)->pluck('amount')->unique()->count() > 1,
        ];

        if ($mode === ReplanMode::Goal && $newGoal->isLessThanOrEqualTo($balance)) {
            return new ReplanPlan(
                ...$current,
                mode: $mode,
                value: $typed,
                outcome: ReplanOutcome::Completes,
                oldGoal: $oldGoal,
                newGoal: $newGoal,
                balance: $balance,
                newUsualAmount: null,
                split: null,
                rows: [],
                archivedIds: [],
                newLastDate: null,
            );
        }

        if ($pending->isEmpty()) {
            throw new InvalidArgumentException(__('No pending scheduled savings to recalculate'));
        }

        $left = $newGoal->minus($balance);

        if (! $left->isPositive()) {
            throw new InvalidArgumentException(__('piggy_bank_not_active'));
        }

        $split = InstalmentSplit::of($left, $mode === ReplanMode::Amount ? $typed : $current['oldUsualAmount']);
        $dates = array_values($this->continuationService->dates($piggyBank, $split->count));
        $lastSavingNumber = $piggyBank->scheduledSavings()->max('saving_number') ?? 0;

        $rows = [];

        foreach ($dates as $offset => $date) {
            $rows[] = [
                'saving_number' => $lastSavingNumber + $offset + 1,
                'amount' => (string) ($offset === $split->count - 1 ? $split->lastAmount : $split->regularAmount)->getAmount(),
                'saving_date' => $date->toDateString(),
                // The dates include today only on a plan's first day, whose first saving gets no reminder (#962)
                'skip_reminder' => $date->toDateString() === $today,
            ];
        }

        $staysAsItIs = $newGoal->isEqualTo($oldGoal)
            && count($rows) === $pending->count()
            && $pending->values()->every(
                fn (ScheduledSaving $saving, int $offset) => $saving->saving_date->toDateString() === $rows[$offset]['saving_date']
                    && CurrencyHelper::money($saving->amount, $currency)->isEqualTo($rows[$offset]['amount'])
            );

        return new ReplanPlan(
            ...$current,
            mode: $mode,
            value: $typed,
            outcome: $staysAsItIs ? ReplanOutcome::Unchanged : ReplanOutcome::Replanned,
            oldGoal: $oldGoal,
            newGoal: $newGoal,
            balance: $balance,
            newUsualAmount: $split->regularAmount,
            split: $split,
            rows: $rows,
            archivedIds: $pending->pluck('id')->all(),
            newLastDate: end($dates),
        );
    }

    /**
     * Store the plan the saver confirmed, or refuse when it is no longer the plan (#573).
     *
     * Under a lock on the piggy bank and its pending savings, the plan is worked out again
     * and compared with the fingerprint of the preview. Only an identical plan is written,
     * and exactly as plan() holds it: the pending savings it lists are archived and its rows
     * are inserted under the next recalculation_version. A changed goal goes to
     * uptodate_final_total, never to final_total, with a goal_changed event. A plan that
     * completes writes the goal and finishes the piggy bank through the normal finish,
     * leaving every saving as it is. An amount change writes no event.
     *
     * @param  string  $fingerprint  ReplanPlan::fingerprint() of the plan the saver saw
     *
     * @throws StalePlanException When the plan changed since the preview; it carries the fresh plan
     * @throws InvalidArgumentException When plan() refuses, or when nothing would change
     */
    public function apply(PiggyBank $piggyBank, ReplanMode $mode, string $value, string $fingerprint): ReplanPlan
    {
        return DB::transaction(function () use ($piggyBank, $mode, $value, $fingerprint) {
            $piggyBank = $this->markService->lockActive($piggyBank);

            $piggyBank->scheduledSavings()
                ->where('status', ScheduledSaving::STATUS_PENDING)
                ->active()
                ->lockForUpdate()
                ->get();

            $plan = $this->plan($piggyBank, $mode, $value);

            if (! hash_equals($plan->fingerprint(), $fingerprint)) {
                throw new StalePlanException($plan);
            }

            if ($plan->outcome === ReplanOutcome::Unchanged) {
                throw new InvalidArgumentException(__('This is already your plan.'));
            }

            if ($plan->outcome === ReplanOutcome::Replanned) {
                $version = ($piggyBank->scheduledSavings()->active()->max('recalculation_version') ?? 1) + 1;

                $piggyBank->scheduledSavings()->whereKey($plan->archivedIds)->update([
                    'archived' => true,
                    'updated_at' => now(),
                ]);

                foreach ($plan->rows as $row) {
                    $piggyBank->scheduledSavings()->create($row + [
                        'status' => ScheduledSaving::STATUS_PENDING,
                        'archived' => false,
                        'recalculation_version' => $version,
                    ]);
                }
            }

            if ($plan->changesGoal()) {
                $piggyBank->uptodate_final_total = (string) $plan->newGoal->getAmount();
                $piggyBank->save();

                $this->events->record(
                    $piggyBank,
                    PiggyBankEventType::GoalChanged,
                    ['goal' => $plan->oldGoal->getAmount()->toFloat()],
                    ['goal' => $plan->newGoal->getAmount()->toFloat()],
                    ['reason' => GoalChangeReason::UserEdit->value],
                );
            }

            if ($plan->outcome === ReplanOutcome::Completes) {
                $this->markService->settleStatus($piggyBank);
            }

            return $plan;
        });
    }

    /**
     * A goal as Money. The goal accessors return a float of at most two decimals, so it is
     * written out at that scale first.
     */
    private function money(float $amount, string $currency): Money
    {
        return CurrencyHelper::money(number_format($amount, 2, '.', ''), $currency);
    }
}

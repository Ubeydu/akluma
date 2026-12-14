<?php

namespace App\Services;

use App\Enums\MoneyPlanChoice;
use App\Enums\PiggyBankEventType;
use App\Enums\SavingsLoweredSource;
use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Whether a scheduled piggy bank reaches its goal if every remaining saving is made in full (#655).
 *
 * Plan-based only: the gap is what is still missing from the goal minus what the pending,
 * non-archived savings will bring in. Skipped savings are not pending, and a skip keeps the
 * pending total, so a skip never opens a gap. Overdue pending savings still count, because
 * the saver can still save or skip them. Arithmetic is in hundredths, as the skip uses.
 */
class ScheduleForecastService
{
    public const ON_TRACK = 'on_track';

    public const BEHIND = 'behind';

    public const AHEAD = 'ahead';

    public const LATE = 'late';

    public function __construct(
        private ScheduledSavingSkipService $skipService,
        private PiggyBankEventService $events,
    ) {}

    /**
     * The forecast the schedule shows, or null when it shows none.
     *
     * Only an active scheduled piggy bank has one. Any shortfall above zero is behind, even
     * a few cents, because a scheduled piggy bank turns done only when nothing remains, so
     * "on track" must mean the plan ends at the goal exactly or beyond it. On track needs a
     * final saving to name its date, so an on-track piggy bank with nothing pending shows
     * nothing.
     *
     * On track becomes late when the final saving is dated before today in the user's
     * timezone (#1040): the plan still adds up to the goal, but its date has passed, so the
     * strip names the overdue savings and no date. On the final saving's own day the plan
     * is still on track. Every pending saving is overdue then, because none is dated after
     * the final one, so overdueCount is the whole pending count. It is 0 in every other state.
     *
     * The end total is the balance plus the pending savings: what the piggy bank holds once
     * every remaining saving is made in full.
     *
     * notYetDueCount is the number of savings a spread would go onto, and 0 when Spread is
     * not offered: when the piggy bank is not behind, when nothing is due after today, or
     * when the shortfall is under one unit, which would only move cents onto the final saving.
     * spreadDetail is that spread in words and rows for the dialog (#1048), null when Spread
     * is not offered.
     *
     * lowerDetail is the mirror for a piggy bank that is ahead (#1105): the lowering of every
     * pending saving that would end the plan at the goal, in words and rows, with the count
     * of savings that go down. It is null in every other state, and when the lowering is not
     * offered because it would leave a saving under one unit.
     *
     * @return array{state: string, gap: string, endTotal: string, finalSaving: ?ScheduledSaving, overdueCount: int, notYetDueCount: int, spreadShares: array<int, int>, spreadDetail: ?array<string, mixed>, lowerDetail: ?array<string, mixed>}|null
     */
    public function forecast(PiggyBank $piggyBank): ?array
    {
        if ($piggyBank->isClassic() || $piggyBank->status !== 'active') {
            return null;
        }

        $pendingMinor = $this->pendingMinor($piggyBank);
        $gapMinor = $this->skipService->toMinor((string) $piggyBank->remaining_amount) - $pendingMinor;
        $endTotalMinor = $this->skipService->toMinor((string) $piggyBank->balance) + $pendingMinor;

        $state = match (true) {
            $gapMinor > 0 => self::BEHIND,
            $gapMinor < 0 => self::AHEAD,
            default => self::ON_TRACK,
        };

        $finalSaving = $piggyBank->finalSaving();

        if ($state === self::ON_TRACK && $finalSaving === null) {
            return null;
        }

        $today = $this->skipService->today($piggyBank);

        if ($state === self::ON_TRACK && $finalSaving->saving_date->toDateString() < $today) {
            $state = self::LATE;
        }

        $overdueCount = $state === self::LATE
            ? $piggyBank->scheduledSavings()->where('status', ScheduledSaving::STATUS_PENDING)->active()->count()
            : 0;

        $gap = (string) BigDecimal::ofUnscaledValue(abs($gapMinor), 2);

        $notYetDue = $state === self::BEHIND && $gapMinor >= 100
            ? $this->skipService->notYetDue($piggyBank, $today)
            : collect();
        $notYetDueCount = $notYetDue->count();

        return [
            'state' => $state,
            'gap' => $gap,
            'endTotal' => (string) BigDecimal::ofUnscaledValue($endTotalMinor, 2),
            'finalSaving' => $finalSaving,
            'overdueCount' => $overdueCount,
            'notYetDueCount' => $notYetDueCount,
            'spreadShares' => $notYetDueCount > 0 ? $this->skipService->spreadShares($gap, $notYetDueCount) : [],
            'spreadDetail' => $this->skipService->spreadDetail($gap, $notYetDue, $piggyBank->currency),
            'lowerDetail' => $state === self::AHEAD
                ? $this->skipService->lowerDetail($this->pendingInDueOrder($piggyBank), -$gapMinor, $piggyBank->currency)
                : null,
        ];
    }

    /**
     * Add the shortfall to the savings not yet due, so the plan reaches the goal.
     *
     * The spreading itself is the skip's ScheduledSavingSkipService::spreadOverNotYetDue(),
     * so both features follow one rule. The piggy bank row is locked first and the gap is
     * worked out again under that lock, so a double submit or a stale tab cannot spread twice.
     * No money moves: the ledger, the balance and the goal are untouched.
     *
     * @return array{absorbing: Collection<int, ScheduledSaving>, shares: array<int, int>} shares maps each absorbing saving's id to its increase in hundredths (#1034)
     *
     * @throws InvalidArgumentException When there is nothing to spread
     */
    public function spreadShortfall(PiggyBank $piggyBank): array
    {
        return DB::transaction(function () use ($piggyBank) {
            $piggyBank = PiggyBank::whereKey($piggyBank->id)->lockForUpdate()->firstOrFail();

            if ($piggyBank->isClassic() || $piggyBank->status !== 'active') {
                throw new InvalidArgumentException(__('forecast_spread_not_available'));
            }

            $gapMinor = $this->gapMinor($piggyBank);

            if ($gapMinor < 100) {
                throw new InvalidArgumentException(__('forecast_spread_not_needed'));
            }

            $gap = (string) BigDecimal::ofUnscaledValue($gapMinor, 2);
            $absorbing = $this->skipService->spreadOverNotYetDue($piggyBank, $gap, $this->skipService->today($piggyBank));
            $shareList = $this->skipService->spreadShares($gap, $absorbing->count());

            $shares = [];
            foreach ($absorbing->values() as $index => $absorbingSaving) {
                $shares[$absorbingSaving->id] = $shareList[$index];
            }

            return ['absorbing' => $absorbing, 'shares' => $shares];
        });
    }

    /**
     * The two plan choices the Add Money dialog shows under "Extra money" (#1105), or null when it asks nothing.
     *
     * The surplus is what the plan would end above the goal once the amount is in as extra
     * money: the amount minus today's gap, so it counts a surplus or a shortfall that was
     * there before. The choices show only when lowerDetail() offers a lowering for it, which
     * rules out a surplus under one unit, an add that only closes a gap, an add that
     * completes the goal, and a lowering that would leave a saving under one unit. The lines
     * are formatted here, so the page does no money arithmetic. The save works the surplus
     * out again under its lock and compares nothing with this.
     *
     * @return array{keep: array{label: string, result: string}, change: array{value: string, label: string, result: string, detail: array<string, mixed>}}|null
     */
    public function addMoneyPlan(PiggyBank $piggyBank, string|float $amount): ?array
    {
        $surplusMinor = $this->skipService->toMinor($amount) - $this->gapMinor($piggyBank);
        $detail = $this->skipService->lowerDetail($this->pendingInDueOrder($piggyBank), $surplusMinor, $piggyBank->currency);

        if ($detail === null) {
            return null;
        }

        return [
            'keep' => [
                'label' => __('plan_keep'),
                'result' => __('plan_keep_over', ['amount' => MoneyFormatHelper::format($surplusMinor / 100, $piggyBank->currency)]),
            ],
            'change' => [
                'value' => MoneyPlanChoice::Lower->value,
                'label' => __('forecast_lower'),
                'result' => __('plan_lower_result'),
                'detail' => $detail,
            ],
        ];
    }

    /**
     * The two plan choices the Take Out confirmation shows (#1105), or null when it asks nothing.
     *
     * The gap is what the plan would end short of the goal once the amount is out: today's
     * gap plus the amount, so it counts a shortfall or a surplus that was there before. The
     * choices show only when that gap is at least one unit and a saving is due after today,
     * which is when the strip would offer Spread afterwards. "Raise my next savings" is that
     * Spread, unchanged, so its detail is spreadDetail() for the gap. The save works the gap
     * out again under its lock and compares nothing with this.
     *
     * @return array{keep: array{label: string, result: string}, change: array{value: string, label: string, result: string, detail: array<string, mixed>}}|null
     */
    public function takeOutPlan(PiggyBank $piggyBank, string|float $amount): ?array
    {
        $gapMinor = $this->gapMinor($piggyBank) + $this->skipService->toMinor($amount);

        if ($gapMinor < 100) {
            return null;
        }

        $gap = (string) BigDecimal::ofUnscaledValue($gapMinor, 2);
        $notYetDue = $this->skipService->notYetDue($piggyBank, $this->skipService->today($piggyBank));
        $detail = $this->skipService->spreadDetail($gap, $notYetDue, $piggyBank->currency);

        if ($detail === null) {
            return null;
        }

        return [
            'keep' => [
                'label' => __('plan_keep'),
                'result' => __('plan_keep_short', ['amount' => MoneyFormatHelper::format($gapMinor / 100, $piggyBank->currency)]),
            ],
            'change' => [
                'value' => MoneyPlanChoice::Raise->value,
                'label' => __('plan_raise'),
                'result' => __('plan_raise_result'),
                'detail' => $detail,
            ],
        ];
    }

    /**
     * Lower every pending saving so the plan ends at the goal, with the goal and the dates unchanged (#1105).
     *
     * The mirror of spreadShortfall() for a plan that would end above the goal. The piggy
     * bank row is locked first and the surplus is worked out again under that lock, so a
     * double submit or a stale tab cannot lower twice. The pending savings are locked in id
     * order, as every other path locks them, then cut in due-date order by
     * ScheduledSavingSkipService::lowerCuts(). Overdue and due-today savings are lowered too:
     * a spread leaves them out so an overdue amount never grows, which does not apply here.
     * No money moves: the ledger, the balance and the goal are untouched. The lowering has no
     * undo, so one savings_lowered event records the pending total before and after.
     *
     * @return array{savings: Collection<int, ScheduledSaving>, cuts: array<int, int>} cuts maps each pending saving's id to its decrease in hundredths
     *
     * @throws InvalidArgumentException When the piggy bank cannot be changed, or the lowering is not offered
     */
    public function lowerSavings(PiggyBank $piggyBank, SavingsLoweredSource $source): array
    {
        return DB::transaction(function () use ($piggyBank, $source) {
            $piggyBank = PiggyBank::whereKey($piggyBank->id)->lockForUpdate()->firstOrFail();

            if ($piggyBank->isClassic() || $piggyBank->status !== 'active') {
                throw new InvalidArgumentException(__('forecast_spread_not_available'));
            }

            $pending = $this->pendingInDueOrder($piggyBank, lock: true);
            $surplusMinor = -$this->gapMinor($piggyBank);

            // Nothing to take off: a second submit, a stale tab, or a plan that was never ahead
            if ($surplusMinor < 100) {
                throw new InvalidArgumentException(__('forecast_spread_not_needed'));
            }

            $cutList = $this->skipService->lowerCuts($pending, $surplusMinor);

            if ($cutList === null) {
                throw new InvalidArgumentException(__('plan_not_changed'));
            }

            $pendingMinor = $pending->sum(fn (ScheduledSaving $saving) => $this->skipService->toMinor($saving->amount));

            $cuts = [];
            foreach ($pending as $index => $saving) {
                $cuts[$saving->id] = $cutList[$index];

                if ($cutList[$index] === 0) {
                    continue;
                }

                $saving->amount = (string) BigDecimal::ofUnscaledValue(
                    $this->skipService->toMinor($saving->amount) - $cutList[$index],
                    2
                );
                $saving->save();
            }

            $this->events->record(
                $piggyBank,
                PiggyBankEventType::SavingsLowered,
                ['pending_total' => (float) ($pendingMinor / 100)],
                ['pending_total' => (float) (($pendingMinor - $surplusMinor) / 100)],
                ['amount' => (float) ($surplusMinor / 100), 'count' => count(array_filter($cutList)), 'source' => $source->value],
            );

            return ['savings' => $pending, 'cuts' => $cuts];
        });
    }

    /**
     * Remaining amount minus the pending savings, in hundredths. Positive means short.
     */
    public function gapMinor(PiggyBank $piggyBank): int
    {
        return $this->skipService->toMinor((string) $piggyBank->remaining_amount) - $this->pendingMinor($piggyBank);
    }

    /**
     * The sum of the pending, non-archived savings, in hundredths.
     */
    private function pendingMinor(PiggyBank $piggyBank): int
    {
        $pendingTotal = $piggyBank->scheduledSavings()
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->active()
            ->sum('amount');

        return $this->skipService->toMinor((string) $pendingTotal);
    }

    /**
     * The pending, non-archived savings in due-date order, the order allocate() pays them in.
     *
     * With lock, the rows are locked in id order, after the caller has locked the piggy bank.
     *
     * @return Collection<int, ScheduledSaving>
     */
    private function pendingInDueOrder(PiggyBank $piggyBank, bool $lock = false): Collection
    {
        $query = $piggyBank->scheduledSavings()
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->active()
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get()
            ->sortBy([['saving_date', 'asc'], ['saving_number', 'asc']])
            ->values();
    }
}

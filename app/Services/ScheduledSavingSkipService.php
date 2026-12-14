<?php

namespace App\Services;

use App\Enums\GoalChangeReason;
use App\Enums\PiggyBankEventType;
use App\Enums\SkipChoice;
use App\Helpers\MoneyFormatHelper;
use App\Helpers\TimezoneHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Skips due savings, either spreading their amount over the savings not yet due (#572) or
 * lowering the goal by it (#1034).
 *
 * The terms, the spread rule and the rounding are settled in
 * dev-notes/implementation-plans/2026-09-23-issue-572-skip-a-saving.md. In short: a saving
 * can be skipped once its due date is today or earlier in the user's timezone. Spread adds
 * its amount only to savings due after today, so no overdue amount grows and the final
 * saving keeps its date; the goal is untouched. Lower my goal writes the lower goal to
 * uptodate_final_total and changes no saving. Either way no money moves, so the balance and
 * the ledger are untouched, and the forecast's gap stays the same. choices() is the one
 * place that decides whether a saving shows Skip and which choices it offers.
 */
class ScheduledSavingSkipService
{
    public function __construct(private PiggyBankEventService $events) {}

    /**
     * The user's local date, as a Y-m-d string.
     *
     * Computed in PHP rather than SQL so the local Test Tools override
     * (Carbon::setTestNow()) applies, as DashboardStatsService does.
     */
    public function today(PiggyBank $piggyBank): string
    {
        return TimezoneHelper::localNow($piggyBank->user->timezone)->toDateString();
    }

    /**
     * Whether the saving is pending, current and due on or before the given date.
     */
    public function isDue(ScheduledSaving $saving, string $today): bool
    {
        return $saving->status === ScheduledSaving::STATUS_PENDING
            && ! $saving->archived
            && $saving->saving_date->toDateString() <= $today;
    }

    /**
     * How many pending savings are due after the given date.
     *
     * Zero means there is nothing to spread a skipped amount over. One query, so the
     * schedule partial can ask once rather than per row.
     */
    public function notYetDueCount(PiggyBank $piggyBank, string $today): int
    {
        return $this->notYetDueQuery($piggyBank, $today)->count();
    }

    /**
     * The pending savings due after the given date, in due-date order.
     *
     * These are the savings a spread goes onto. The dialogs need each one's date and current
     * amount for their "Now" and "New" rows (#1048), which the count alone cannot give.
     *
     * @return Collection<int, ScheduledSaving>
     */
    public function notYetDue(PiggyBank $piggyBank, string $today): Collection
    {
        return $this->notYetDueQuery($piggyBank, $today)
            ->orderBy('saving_date')
            ->orderBy('saving_number')
            ->get(['id', 'saving_number', 'saving_date', 'amount']);
    }

    /**
     * The due savings that Skip can be offered on, in due-date order, from every page of the schedule.
     *
     * Pending, current savings due on or before the given date, without a saving dated the
     * piggy bank's creation day while that day lasts (#1033). This is the "N" of "All N due"
     * and the dialog's list (#1048).
     *
     * @return Collection<int, ScheduledSaving>
     */
    public function skippableDue(PiggyBank $piggyBank, string $today): Collection
    {
        $creationDay = $this->creationDay($piggyBank);

        return $piggyBank->scheduledSavings()
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->active()
            ->whereDate('saving_date', '<=', $today)
            ->orderBy('saving_date')
            ->orderBy('saving_number')
            ->get()
            ->reject(fn (ScheduledSaving $saving) => $today === $creationDay && $saving->saving_date->toDateString() === $creationDay)
            ->values();
    }

    /**
     * What skipping this saving can do, in the order the dialog offers them. Empty means no Skip.
     *
     * Runs no query: the caller passes today and the not-yet-due count, asked once per page.
     *
     * @return array<int, SkipChoice>
     */
    public function choices(PiggyBank $piggyBank, ScheduledSaving $saving, string $today, int $notYetDueCount): array
    {
        return $this->choicesFor($piggyBank, collect([$saving]), $today, $notYetDueCount);
    }

    /**
     * What skipping these savings together can do. Empty means they cannot be skipped.
     *
     * Every saving must be due, on an active scheduled piggy bank (#648), and not dated the
     * piggy bank's creation day while that day lasts (#1033). Spread needs a saving due after
     * today. Lower my goal needs the goal to stay above zero, so it never completes an empty
     * plan (decided 2026-11-09).
     *
     * @param  Collection<int, ScheduledSaving>  $savings
     * @return array<int, SkipChoice>
     */
    public function choicesFor(PiggyBank $piggyBank, Collection $savings, string $today, int $notYetDueCount): array
    {
        if ($savings->isEmpty() || $piggyBank->status !== 'active' || $piggyBank->isClassic()) {
            return [];
        }

        $creationDay = $this->creationDay($piggyBank);

        foreach ($savings as $saving) {
            if ($saving->piggy_bank_id !== $piggyBank->id || ! $this->isDue($saving, $today)) {
                return [];
            }

            if ($today === $creationDay && $saving->saving_date->toDateString() === $creationDay) {
                return [];
            }
        }

        $choices = [];

        if ($notYetDueCount > 0) {
            $choices[] = SkipChoice::Spread;
        }

        if ($this->toMinor((string) $piggyBank->current_goal) - $this->totalMinor($savings) > 0) {
            $choices[] = SkipChoice::LowerGoal;
        }

        return $choices;
    }

    /**
     * What each absorbing saving gains, in hundredths, in due-date order.
     *
     * Whole currency units only: every saving gets the same whole share, the leftover
     * units go one each to the earliest, and any cents of the amount go on the last one,
     * which is the final saving. The parts always add up to the amount.
     *
     * @return array<int, int>
     */
    public function spreadShares(string|float $amount, int $count): array
    {
        $amountMinor = $this->toMinor($amount);
        $wholeUnits = intdiv($amountMinor, 100);
        $cents = $amountMinor % 100;

        $share = intdiv($wholeUnits, $count);
        $leftoverUnits = $wholeUnits % $count;

        $shares = [];
        for ($index = 0; $index < $count; $index++) {
            $shares[$index] = ($share + ($index < $leftoverUnits ? 1 : 0)) * 100;
        }
        $shares[$count - 1] += $cents;

        return $shares;
    }

    /**
     * What each pending saving loses when a surplus is taken off the plan, in hundredths (#1105).
     *
     * The mirror of spreadShares() for a plan that would end above the goal, and proportional
     * because plans are often uneven: each saving loses the same share of its amount, in whole
     * currency units. A saving's cut is its amount times the surplus's whole units, divided by
     * the pending total and rounded down. The units still to cut go one each to the savings
     * with the largest remainder of that division, the earliest first on a tie, and any cents
     * of the surplus come off the last saving, where spreadShares() puts them. The cuts always
     * add up to the surplus and no saving goes up.
     *
     * Null when the lowering is not offered: a surplus under one unit, or a cut that would
     * leave any saving under one unit (#1105, Decision 1). The products go through BigInteger,
     * because an amount times the surplus passes 64 bits for a large goal in a currency such
     * as IDR.
     *
     * @param  Collection<int, ScheduledSaving>  $pending  In due-date order
     * @return array<int, int>|null Each saving's cut, in the order given
     */
    public function lowerCuts(Collection $pending, int $surplusMinor): ?array
    {
        $amounts = $pending->values()->map(fn (ScheduledSaving $saving) => $this->toMinor($saving->amount))->all();
        $pendingMinor = array_sum($amounts);

        if ($surplusMinor < 100 || $pendingMinor <= 0) {
            return null;
        }

        $wholeUnits = intdiv($surplusMinor, 100);
        $cents = $surplusMinor % 100;

        $cuts = [];
        $remainders = [];
        foreach ($amounts as $index => $amountMinor) {
            [$quotient, $remainder] = BigInteger::of($amountMinor)->multipliedBy($wholeUnits)->quotientAndRemainder($pendingMinor);
            $cuts[$index] = $quotient->toInt();
            $remainders[$index] = $remainder;
        }

        $byRemainder = array_keys($amounts);
        usort($byRemainder, fn (int $first, int $second) => $remainders[$second]->compareTo($remainders[$first]) ?: $first <=> $second);

        foreach (array_slice($byRemainder, 0, $wholeUnits - array_sum($cuts)) as $index) {
            $cuts[$index]++;
        }

        $cuts = array_map(fn (int $units) => $units * 100, $cuts);
        $cuts[count($cuts) - 1] += $cents;

        foreach ($amounts as $index => $amountMinor) {
            if ($amountMinor - $cuts[$index] < 100) {
                return null;
            }
        }

        return $cuts;
    }

    /**
     * A spread put into words and rows, formatted here so no page does money arithmetic (#1048).
     *
     * Only the savings that grow count: a share is zero when the amount has fewer whole units
     * than there are savings. The sentence names one increase, two ("or") or a range, since
     * spreadShares() gives at most three different ones. The groups are runs of neighbouring
     * growing savings with the same current amount and the same increase; only the first
     * three are returned, and "more" counts the savings in the rest. Null when nothing grows.
     *
     * @param  Collection<int, ScheduledSaving>  $notYetDue  In due-date order, as notYetDue() returns them
     * @return array{sentence: string, show: string, hide: string, from: string, groups: array<int, array{label: string, now: string, new: string}>, more: ?string}|null
     */
    public function spreadDetail(string|float $amount, Collection $notYetDue, string $currency): ?array
    {
        if ($notYetDue->isEmpty()) {
            return null;
        }

        $shares = $this->spreadShares($amount, $notYetDue->count());
        $format = fn (int $minor) => MoneyFormatHelper::format($minor / 100, $currency);

        $growingCount = 0;
        $firstGrowing = null;
        $groups = [];

        foreach ($notYetDue->values() as $index => $saving) {
            $share = $shares[$index];
            if ($share === 0) {
                continue;
            }

            $growingCount++;
            $firstGrowing ??= $saving;
            $nowMinor = $this->toMinor($saving->amount);

            $lastGroup = array_key_last($groups);
            if ($lastGroup !== null && $groups[$lastGroup]['now'] === $nowMinor && $groups[$lastGroup]['share'] === $share) {
                $groups[$lastGroup]['count']++;
            } else {
                $groups[] = ['now' => $nowMinor, 'share' => $share, 'count' => 1];
            }
        }

        if ($growingCount === 0) {
            return null;
        }

        $increases = array_values(array_unique(array_column($groups, 'share')));
        sort($increases);
        $low = $format($increases[0]);
        $high = $format($increases[count($increases) - 1]);

        $sentence = match (true) {
            $growingCount === 1 => __('skip_spread_sentence_one', ['amount' => $low]),
            count($increases) === 1 => __('skip_spread_sentence_same', ['count' => $growingCount, 'amount' => $low]),
            count($increases) === 2 => __('skip_spread_sentence_two', ['count' => $growingCount, 'low' => $low, 'high' => $high]),
            default => __('skip_spread_sentence_range', ['count' => $growingCount, 'low' => $low, 'high' => $high]),
        };

        $moreCount = array_sum(array_column(array_slice($groups, 3), 'count'));

        return [
            'sentence' => $sentence,
            'show' => $growingCount === 1 ? __('skip_amounts_show_one') : __('skip_amounts_show'),
            'hide' => $growingCount === 1 ? __('skip_amounts_hide_one') : __('skip_amounts_hide'),
            'from' => __('skip_amounts_from', ['date' => $firstGrowing->saving_date->translatedFormat('j F Y')]),
            'groups' => array_map(fn (array $group) => [
                'label' => $group['count'] === 1
                    ? __('skip_amounts_group_one')
                    : __('skip_amounts_group_many', ['count' => $group['count']]),
                'now' => $format($group['now']),
                'new' => $format($group['now'] + $group['share']),
            ], array_slice($groups, 0, 3)),
            'more' => match (true) {
                $moreCount === 0 => null,
                $moreCount === 1 => __('skip_amounts_more_one'),
                default => __('skip_amounts_more_many', ['count' => $moreCount]),
            },
        ];
    }

    /**
     * A lowering put into words and rows, in the shape spreadDetail() returns (#1105).
     *
     * Built from lowerCuts(), so the dialogs show exactly what a lowering would write, and
     * <x-spread-amounts> renders it as it renders a spread. Only the savings that go down
     * count: a small saving's cut can be zero beside larger ones. The sentence names one
     * decrease, two ("or") or a range. The groups are runs of neighbouring lowered savings
     * with the same current amount and the same cut; only the first three are returned, and
     * "more" counts the savings in the rest. count is the number of savings that go down,
     * for the forecast strip's label. Null when the lowering is not offered.
     *
     * @param  Collection<int, ScheduledSaving>  $pending  In due-date order
     * @return array{sentence: string, show: string, hide: string, from: string, groups: array<int, array{label: string, now: string, new: string}>, more: ?string, count: int}|null
     */
    public function lowerDetail(Collection $pending, int $surplusMinor, string $currency): ?array
    {
        $cuts = $this->lowerCuts($pending, $surplusMinor);

        if ($cuts === null) {
            return null;
        }

        $format = fn (int $minor) => MoneyFormatHelper::format($minor / 100, $currency);

        $loweredCount = 0;
        $firstLowered = null;
        $groups = [];

        foreach ($pending->values() as $index => $saving) {
            $cut = $cuts[$index];
            if ($cut === 0) {
                continue;
            }

            $loweredCount++;
            $firstLowered ??= $saving;
            $nowMinor = $this->toMinor($saving->amount);

            $lastGroup = array_key_last($groups);
            if ($lastGroup !== null && $groups[$lastGroup]['now'] === $nowMinor && $groups[$lastGroup]['cut'] === $cut) {
                $groups[$lastGroup]['count']++;
            } else {
                $groups[] = ['now' => $nowMinor, 'cut' => $cut, 'count' => 1];
            }
        }

        $decreases = array_values(array_unique(array_column($groups, 'cut')));
        sort($decreases);
        $low = $format($decreases[0]);
        $high = $format($decreases[count($decreases) - 1]);

        $sentence = match (true) {
            $loweredCount === 1 => __('lower_savings_sentence_one', ['amount' => $low]),
            count($decreases) === 1 => __('lower_savings_sentence_same', ['count' => $loweredCount, 'amount' => $low]),
            count($decreases) === 2 => __('lower_savings_sentence_two', ['count' => $loweredCount, 'low' => $low, 'high' => $high]),
            default => __('lower_savings_sentence_range', ['count' => $loweredCount, 'low' => $low, 'high' => $high]),
        };

        $moreCount = array_sum(array_column(array_slice($groups, 3), 'count'));

        return [
            'sentence' => $sentence,
            'show' => $loweredCount === 1 ? __('skip_amounts_show_one') : __('skip_amounts_show'),
            'hide' => $loweredCount === 1 ? __('skip_amounts_hide_one') : __('skip_amounts_hide'),
            'from' => __('skip_amounts_from', ['date' => $firstLowered->saving_date->translatedFormat('j F Y')]),
            'groups' => array_map(fn (array $group) => [
                'label' => $group['count'] === 1
                    ? __('skip_amounts_group_one')
                    : __('skip_amounts_group_many', ['count' => $group['count']]),
                'now' => $format($group['now']),
                'new' => $format($group['now'] - $group['cut']),
            ], array_slice($groups, 0, 3)),
            'more' => match (true) {
                $moreCount === 0 => null,
                $moreCount === 1 => __('skip_amounts_more_one'),
                default => __('skip_amounts_more_many', ['count' => $moreCount]),
            },
            'count' => $loweredCount,
        ];
    }

    /**
     * The Skip dialog for the picked savings, formatted here so the page does no money arithmetic (#1048).
     *
     * The dialog always starts from one saving's Skip pill, the anchor, which stays picked.
     * Runs no query: the caller passes the two sets it read once, notYetDue() and
     * skippableDue(), with today, the goal and the balance in hundredths, and the end date,
     * null once it has passed.
     *
     * scope is the switch between the anchor alone and every due saving. It is null when no
     * other due saving can be skipped together with the anchor, and it carries no all_label
     * when skipping every one of them would leave a goal of 0. list, built only when asked
     * for, has one row per due saving; a row that is not addable would leave nothing to offer
     * if it joined the picked ones.
     *
     * @param  Collection<int, ScheduledSaving>  $picked  Contains the anchor
     * @param  Collection<int, ScheduledSaving>  $notYetDue
     * @param  Collection<int, ScheduledSaving>  $skippableDue
     * @return array{ids: array<int, int>, anchor_id: int, title: string, amount: string, confirm: string, scope: ?array{mode: string, all_label: ?string, chosen: string, link: string, hide: string}, options: array<int, array<string, mixed>>, list: ?array<int, array{id: int, label: string, amount: string, picked: bool, fixed: bool, addable: bool}>}
     */
    public function dialogFor(PiggyBank $piggyBank, Collection $picked, ScheduledSaving $anchor, Collection $notYetDue, Collection $skippableDue, string $today, int $goalMinor, int $balanceMinor, ?string $endDate, bool $withList = false): array
    {
        $format = fn (int $minor) => MoneyFormatHelper::format($minor / 100, $piggyBank->currency);
        $offers = fn (Collection $savings) => $this->choicesFor($piggyBank, $savings, $today, $notYetDue->count()) !== [];

        $picked = $picked->sortBy([['saving_date', 'asc'], ['saving_number', 'asc']])->values();
        $pickedIds = $picked->pluck('id')->all();
        $totalMinor = $this->totalMinor($picked);
        $ends = $endDate === null ? null : __('skip_dialog_ends', ['date' => $endDate]);

        $options = [];

        foreach ($this->choicesFor($piggyBank, $picked, $today, $notYetDue->count()) as $choice) {
            if ($choice === SkipChoice::Spread) {
                $options[] = [
                    'value' => $choice->value,
                    'label' => __('skip_choice_spread'),
                    'detail' => $this->spreadDetail((string) BigDecimal::ofUnscaledValue($totalMinor, 2), $notYetDue, $piggyBank->currency),
                    'goal' => __('skip_dialog_goal', ['goal' => $format($goalMinor)]),
                    'ends' => $ends,
                ];
            } else {
                $newGoalMinor = $goalMinor - $totalMinor;

                $options[] = [
                    'value' => $choice->value,
                    'label' => __('skip_choice_lower_goal'),
                    'goal' => __('skip_dialog_new_goal', ['goal' => $format($newGoalMinor)]),
                    'ends' => $ends,
                    'completes' => $newGoalMinor <= $balanceMinor ? __('skip_dialog_completes') : null,
                ];
            }
        }

        $others = $skippableDue->reject(fn (ScheduledSaving $saving) => $saving->id === $anchor->id);
        $scope = null;

        if ($others->contains(fn (ScheduledSaving $saving) => $offers(collect([$anchor, $saving])))) {
            $allOffered = $offers($skippableDue);

            $scope = [
                'mode' => match (true) {
                    $picked->count() === 1 => 'one',
                    $allOffered && $picked->count() === $skippableDue->count() => 'all',
                    default => 'custom',
                },
                'all_label' => $allOffered ? __('skip_scope_all', ['count' => $skippableDue->count()]) : null,
                'chosen' => __('skip_scope_chosen', ['count' => $picked->count(), 'total' => $skippableDue->count()]),
                'link' => $allOffered ? __('skip_scope_choose') : __('skip_scope_choose_more'),
                'hide' => __('skip_scope_hide_list'),
            ];
        }

        $list = null;

        if ($withList) {
            $list = $skippableDue->map(function (ScheduledSaving $saving) use ($picked, $pickedIds, $anchor, $format, $offers) {
                $isPicked = in_array($saving->id, $pickedIds, true);

                return [
                    'id' => $saving->id,
                    'label' => __('skip_list_row', ['number' => $saving->saving_number, 'date' => $saving->saving_date->translatedFormat('j F Y')]),
                    'amount' => $format($this->toMinor($saving->amount)),
                    'picked' => $isPicked,
                    'fixed' => $saving->id === $anchor->id,
                    'addable' => $isPicked || $offers($picked->concat([$saving])),
                ];
            })->values()->all();
        }

        return [
            'ids' => $pickedIds,
            'anchor_id' => $anchor->id,
            'title' => $picked->count() === 1
                ? __('skip_dialog_title_one', ['number' => $picked->first()->saving_number])
                : __('skip_dialog_title_many', ['count' => $picked->count()]),
            'amount' => $format($totalMinor),
            'confirm' => $picked->count() === 1
                ? __('skip_dialog_confirm')
                : __('skip_dialog_confirm_many', ['count' => $picked->count()]),
            'scope' => $scope,
            'options' => $options,
            'list' => $list,
        ];
    }

    /**
     * The savings picked in the Skip dialog, in due-date order, refused as a whole when they cannot be skipped together.
     *
     * Reads without a lock, for the preview; skipSeveral() decides again under locks. The
     * anchor must be among the ids, every id must be a saving of this piggy bank, and
     * choicesFor() must offer something for the set.
     *
     * @param  array<int, int|string>  $ids
     * @return Collection<int, ScheduledSaving>
     *
     * @throws InvalidArgumentException When the savings cannot be skipped together
     */
    public function pickedForSkip(PiggyBank $piggyBank, array $ids, int $anchorId, string $today, int $notYetDueCount): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        $savings = ScheduledSaving::whereIn('id', $ids)
            ->where('piggy_bank_id', $piggyBank->id)
            ->orderBy('saving_date')
            ->orderBy('saving_number')
            ->get();

        if ($ids === []
            || $savings->count() !== count($ids)
            || ! in_array($anchorId, $ids, true)
            || $this->choicesFor($piggyBank, $savings, $today, $notYetDueCount) === []) {
            throw new InvalidArgumentException(__('skip_saving_not_available'));
        }

        return $savings;
    }

    /**
     * Skip one saving. A wrapper over skipSeveral() for the single-saving callers.
     *
     * @return Collection<int, ScheduledSaving> The savings that absorbed the amount, empty for Lower my goal
     *
     * @throws InvalidArgumentException When the saving cannot be skipped this way
     */
    public function skip(ScheduledSaving $saving, SkipChoice $choice = SkipChoice::Spread): Collection
    {
        return $this->skipSeveral($saving->piggyBank, [$saving->id], $choice)['absorbing'];
    }

    /**
     * Skip these savings together, all or nothing, and spread their total or lower the goal by it.
     *
     * Locks the piggy bank, then the savings, and decides from the locked rows through
     * choicesFor(), so a double submit or a stale tab cannot skip twice. The skipped rows keep
     * their own amounts as history. Lower my goal records goal_changed and then runs the
     * normal finish path, so a goal at or below the balance completes the piggy bank.
     *
     * @param  array<int, int|string>  $ids
     * @return array{skipped: Collection<int, ScheduledSaving>, absorbing: Collection<int, ScheduledSaving>, shares: array<int, int>} shares maps each absorbing saving's id to its increase in hundredths
     *
     * @throws InvalidArgumentException When the savings cannot be skipped this way
     */
    public function skipSeveral(PiggyBank $piggyBank, array $ids, SkipChoice $choice): array
    {
        return DB::transaction(function () use ($piggyBank, $ids, $choice) {
            $piggyBank = PiggyBank::whereKey($piggyBank->id)->lockForUpdate()->firstOrFail();

            $ids = array_values(array_unique(array_map('intval', $ids)));
            $savings = ScheduledSaving::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

            if ($ids === [] || $savings->count() !== count($ids)) {
                throw new InvalidArgumentException(__('skip_saving_not_available'));
            }

            $savings = $savings->sortBy([['saving_date', 'asc'], ['saving_number', 'asc']])->values();
            $today = $this->today($piggyBank);
            $notYetDueCount = $this->notYetDueCount($piggyBank, $today);
            $choices = $this->choicesFor($piggyBank, $savings, $today, $notYetDueCount);

            if (! in_array($choice, $choices, true)) {
                throw new InvalidArgumentException($choices !== [] && $choice === SkipChoice::Spread
                    ? __('skip_saving_nothing_to_spread')
                    : __('skip_saving_not_available'));
            }

            $total = (string) BigDecimal::ofUnscaledValue($this->totalMinor($savings), 2);
            $absorbing = collect();
            $shares = [];

            if ($choice === SkipChoice::Spread) {
                $absorbing = $this->spreadOverNotYetDue($piggyBank, $total, $today);
                $shareList = $this->spreadShares($total, $absorbing->count());
                foreach ($absorbing->values() as $index => $absorbingSaving) {
                    $shares[$absorbingSaving->id] = $shareList[$index];
                }
            }

            foreach ($savings as $saving) {
                $saving->update(['status' => ScheduledSaving::STATUS_SKIPPED]);

                // The only record of when a skip happened, since a skip writes no ledger row (#472)
                $this->events->record(
                    $piggyBank,
                    PiggyBankEventType::SavingSkipped,
                    ['status' => ScheduledSaving::STATUS_PENDING, 'amount' => (float) $saving->amount, 'saving_date' => $saving->saving_date->toDateString()],
                    ['status' => ScheduledSaving::STATUS_SKIPPED],
                    $choice === SkipChoice::Spread
                        ? ['choice' => $choice->value, 'spread_over' => $absorbing->count()]
                        : ['choice' => $choice->value],
                    $saving,
                );
            }

            if ($choice === SkipChoice::LowerGoal) {
                $this->lowerGoal($piggyBank, $savings, $total);
            }

            return ['skipped' => $savings, 'absorbing' => $absorbing, 'shares' => $shares];
        });
    }

    /**
     * Add an amount to the savings due after the given date, split by spreadShares().
     *
     * The one place that changes saving amounts for a spread: a skip (#572) and the
     * forecast's catch-up (#655) both come through here. Locks the absorbing rows, so a
     * caller that checks something first runs both inside one transaction.
     *
     * @return Collection<int, ScheduledSaving> The savings that absorbed the amount
     *
     * @throws InvalidArgumentException When no saving is due after the date
     */
    public function spreadOverNotYetDue(PiggyBank $piggyBank, string|float $amount, string $today): Collection
    {
        return DB::transaction(function () use ($piggyBank, $amount, $today) {
            $absorbingSavings = $this->notYetDueQuery($piggyBank, $today)
                ->orderBy('saving_date')
                ->orderBy('saving_number')
                ->lockForUpdate()
                ->get();

            if ($absorbingSavings->isEmpty()) {
                throw new InvalidArgumentException(__('skip_saving_nothing_to_spread'));
            }

            $shares = $this->spreadShares($amount, $absorbingSavings->count());

            foreach ($absorbingSavings->values() as $index => $absorbingSaving) {
                $absorbingSaving->amount = (string) BigDecimal::ofUnscaledValue(
                    $this->toMinor($absorbingSaving->amount) + $shares[$index],
                    2
                );
                $absorbingSaving->save();
            }

            return $absorbingSavings;
        });
    }

    /**
     * A decimal(19,2) amount as an integer count of hundredths.
     */
    public function toMinor(string|float $amount): int
    {
        return BigDecimal::of((string) $amount)->toScale(2)->getUnscaledValue()->toInt();
    }

    /**
     * Lower the goal by the skipped total, record why, then finish the piggy bank if nothing is left.
     *
     * The new goal goes to uptodate_final_total; final_total is the original goal and never
     * changes (#470, #573). The pending total drops by the same amount, so the forecast's gap
     * is unchanged. settleStatus() is resolved here rather than injected, because
     * ScheduledSavingMarkService already takes this service in its constructor.
     *
     * @param  Collection<int, ScheduledSaving>  $savings
     */
    private function lowerGoal(PiggyBank $piggyBank, Collection $savings, string $total): void
    {
        $oldGoalMinor = $this->toMinor((string) $piggyBank->current_goal);
        $oldGoal = (string) BigDecimal::ofUnscaledValue($oldGoalMinor, 2);
        $newGoal = (string) BigDecimal::ofUnscaledValue($oldGoalMinor - $this->toMinor($total), 2);

        $piggyBank->uptodate_final_total = $newGoal;
        $piggyBank->save();

        $this->events->record(
            $piggyBank,
            PiggyBankEventType::GoalChanged,
            ['goal' => (float) $oldGoal],
            ['goal' => (float) $newGoal],
            ['reason' => GoalChangeReason::SavingSkipped->value, 'amount' => (float) $total],
            $savings->count() === 1 ? $savings->first() : null,
        );

        app(ScheduledSavingMarkService::class)->settleStatus($piggyBank);
    }

    /**
     * The piggy bank's creation date in the saver's timezone, as a Y-m-d string.
     *
     * created_at is in the application timezone, so it is converted before comparing with
     * today(), as PiggyBankEventService::recordDeletion() does.
     */
    private function creationDay(PiggyBank $piggyBank): string
    {
        return $piggyBank->created_at->copy()
            ->setTimezone(TimezoneHelper::normalizeOrUtc($piggyBank->user->timezone))
            ->toDateString();
    }

    /**
     * The savings' amounts added up, in hundredths.
     *
     * @param  Collection<int, ScheduledSaving>  $savings
     */
    private function totalMinor(Collection $savings): int
    {
        return $savings->sum(fn (ScheduledSaving $saving) => $this->toMinor($saving->amount));
    }

    /**
     * Pending, current savings of the piggy bank due after the given date.
     */
    private function notYetDueQuery(PiggyBank $piggyBank, string $today): HasMany
    {
        return $piggyBank->scheduledSavings()
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->active()
            ->whereDate('saving_date', '>', $today);
    }
}

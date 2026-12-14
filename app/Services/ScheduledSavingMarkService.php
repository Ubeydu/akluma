<?php

namespace App\Services;

use App\Enums\PiggyBankEventActor;
use App\Enums\PiggyBankEventType;
use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Marks a scheduled saving as saved or pending, and settles the piggy bank's status (#846).
 *
 * The one place that does either. The checkbox, Add Money, marking several savings at once
 * (#846) and Add Money paying pending savings (#847) all come through here, so no two paths
 * can work out the ledger row, the saved amount or the done check differently.
 */
class ScheduledSavingMarkService
{
    public function __construct(
        private ScheduledSavingSkipService $skipService,
        private PiggyBankEventService $events,
    ) {}

    /**
     * Refuse a piggy bank that is not an active scheduled one (#469).
     *
     * The page disables the checkboxes and the money form for paused, cancelled and done
     * piggy banks, so only a stale tab or a hand-built request is refused here.
     *
     * @throws InvalidArgumentException When the piggy bank is not active
     */
    public function ensureActive(PiggyBank $piggyBank): void
    {
        if ($piggyBank->status !== 'active' || $piggyBank->isClassic()) {
            throw new InvalidArgumentException(__('piggy_bank_not_active'));
        }
    }

    /**
     * Lock the piggy bank's row, then refuse it unless it is active.
     *
     * Callers run this inside their transaction, before locking any saving.
     *
     * @throws InvalidArgumentException When the piggy bank is not active
     */
    public function lockActive(PiggyBank $piggyBank): PiggyBank
    {
        $piggyBank = PiggyBank::whereKey($piggyBank->id)->lockForUpdate()->firstOrFail();

        $this->ensureActive($piggyBank);

        return $piggyBank;
    }

    /**
     * The ids of the pending savings due today or earlier in the saver's timezone, oldest first.
     *
     * "Select all up to today" (#846). Due means what it means for Skip (#572), and every
     * page of the schedule counts, not only the first 50 rows.
     *
     * @return array<int, int>
     */
    public function dueIds(PiggyBank $piggyBank): array
    {
        $today = $this->skipService->today($piggyBank);

        return $piggyBank->scheduledSavings()
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->active()
            ->orderBy('saving_date')
            ->orderBy('saving_number')
            ->get()
            ->filter(fn (ScheduledSaving $saving) => $this->skipService->isDue($saving, $today))
            ->pluck('id')
            ->values()
            ->all();
    }

    /**
     * The picked savings in due-date order, refusing the whole list when any one cannot be marked.
     *
     * Every id must be a pending, current saving of this piggy bank. One that was saved,
     * skipped or replaced after the page opened, or belongs elsewhere, refuses them all, so
     * what the saver confirmed is exactly what gets saved, or nothing is.
     *
     * @param  array<int, int|string>  $ids
     * @return Collection<int, ScheduledSaving>
     *
     * @throws InvalidArgumentException When any picked saving cannot be marked
     */
    public function pickedSavings(PiggyBank $piggyBank, array $ids, bool $lock = false): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        $query = ScheduledSaving::whereIn('id', $ids)->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $savings = $query->get();

        $markable = $savings->filter(fn (ScheduledSaving $saving) => $saving->piggy_bank_id === $piggyBank->id
            && $saving->status === ScheduledSaving::STATUS_PENDING
            && ! $saving->archived);

        if ($ids === [] || $markable->count() !== count($ids)) {
            throw new InvalidArgumentException(__('mark_several_refused'));
        }

        return $savings->sortBy([['saving_date', 'asc'], ['saving_number', 'asc']])->values();
    }

    /**
     * What marking these savings records, formatted here so the page does no money arithmetic.
     *
     * The bottom bar and the confirmation dialog show only this.
     *
     * @param  Collection<int, ScheduledSaving>  $savings
     * @return array{ids: array<int, int>, count: int, selected: string, total: string, title: string, rows: array<int, array{0: string, 1: string}>, total_row: array{0: string, 1: string}}
     */
    public function preview(PiggyBank $piggyBank, Collection $savings): array
    {
        $count = $savings->count();
        $form = $count === 1 ? 'one' : 'many';
        $totalMinor = $savings->sum(fn (ScheduledSaving $saving) => $this->skipService->toMinor($saving->amount));

        return [
            'ids' => $savings->pluck('id')->all(),
            'count' => $count,
            'selected' => __("mark_several_selected_{$form}", ['count' => $count]),
            'total' => __('mark_several_total', ['amount' => MoneyFormatHelper::format($totalMinor / 100, $piggyBank->currency)]),
            'title' => __("mark_several_title_{$form}", ['count' => $count]),
            'rows' => $savings->map(fn (ScheduledSaving $saving) => [
                $saving->saving_date->translatedFormat('d F Y'),
                MoneyFormatHelper::format($saving->amount, $piggyBank->currency),
            ])->all(),
            'total_row' => [__('Total'), MoneyFormatHelper::format($totalMinor / 100, $piggyBank->currency)],
        ];
    }

    /**
     * Which pending savings an amount pays in full, oldest first, and what is left over (#847).
     *
     * Reads the pending, current savings in the order Skip uses (date, then number) and covers
     * them one by one while the money covers all of the next one, so no pending saving is
     * skipped over. Saved, skipped and replaced savings are never read. Works in hundredths.
     * With lock, the savings are locked in id order, after the caller has locked the piggy bank.
     *
     * @return array{covered: Collection<int, ScheduledSaving>, next: ?ScheduledSaving, leftover_minor: int, completes_goal: bool}
     */
    public function allocate(PiggyBank $piggyBank, string|float $amount, bool $lock = false): array
    {
        $query = $piggyBank->scheduledSavings()
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->active()
            ->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        $pending = $query->get()
            ->sortBy([['saving_date', 'asc'], ['saving_number', 'asc']])
            ->values();

        $amountMinor = $this->skipService->toMinor($amount);
        $leftoverMinor = $amountMinor;
        $covered = collect();
        $next = null;

        foreach ($pending as $saving) {
            $savingMinor = $this->skipService->toMinor($saving->amount);
            if ($savingMinor > $leftoverMinor) {
                $next = $saving;
                break;
            }

            $covered->push($saving);
            $leftoverMinor -= $savingMinor;
        }

        return [
            'covered' => $covered,
            'next' => $next,
            'leftover_minor' => $leftoverMinor,
            'completes_goal' => $amountMinor >= $this->skipService->toMinor($piggyBank->remaining_amount),
        ];
    }

    /**
     * What the "What is this money for?" dialog shows for an amount, formatted here (#847).
     *
     * The page only displays it, so it does no money arithmetic. The ids travel back with the
     * save, which refuses when the savings the money covers have changed since. The copy is
     * kept to labels and figures; the list shows what is marked, so no sentence explains it.
     *
     * @param  array{covered: Collection<int, ScheduledSaving>, next: ?ScheduledSaving, leftover_minor: int, completes_goal: bool}  $allocation
     * @return array{mode: string, button: string, rows: array<int, array{date: string, amount: string, overdue: bool}>, leftover: ?array{heading: ?string, toward_label: string, toward_text: string}, all_covered: ?string, completes_goal: bool, saving_ids: array<int, int>, next_saving_id: ?int}
     */
    public function addMoneyPreview(PiggyBank $piggyBank, string|float $amount, array $allocation): array
    {
        $format = fn (int $minor): string => MoneyFormatHelper::format($minor / 100, $piggyBank->currency);
        $today = $this->skipService->today($piggyBank);
        $amountMinor = $this->skipService->toMinor($amount);
        $leftoverMinor = $allocation['leftover_minor'];
        $covered = $allocation['covered'];
        $next = $allocation['next'];

        $leftover = null;
        if ($next && $leftoverMinor > 0) {
            $leftover = [
                'heading' => $covered->isEmpty() ? null : __('add_money_leftover_heading', ['amount' => $format($leftoverMinor)]),
                'toward_label' => __('add_money_toward_label', ['date' => $next->saving_date->translatedFormat('j F')]),
                'toward_text' => __('add_money_toward_text', [
                    'amount' => $format($leftoverMinor),
                    'planned' => MoneyFormatHelper::format($next->amount, $piggyBank->currency),
                ]),
            ];
        }

        return [
            'mode' => 'question',
            'button' => __('add_money_button', ['amount' => $format($amountMinor)]),
            'rows' => $covered->map(fn (ScheduledSaving $saving) => [
                'date' => $saving->saving_date->translatedFormat('d F Y'),
                'amount' => MoneyFormatHelper::format($saving->amount, $piggyBank->currency),
                'overdue' => $saving->saving_date->toDateString() < $today,
            ])->all(),
            'leftover' => $leftover,
            'all_covered' => ! $next && $leftoverMinor > 0 ? __('add_money_all_covered', ['amount' => $format($leftoverMinor)]) : null,
            'completes_goal' => $allocation['completes_goal'],
            'saving_ids' => $covered->pluck('id')->all(),
            'next_saving_id' => $next?->id,
        ];
    }

    /**
     * Mark each picked saving as saved with its planned amount, all or nothing (#846).
     *
     * Locks the piggy bank, then the picked savings in id order, so two overlapping requests
     * queue rather than deadlock. The done check runs once, after the last saving.
     *
     * @param  array<int, int|string>  $ids
     * @return Collection<int, ScheduledSaving> The savings that were marked
     *
     * @throws InvalidArgumentException When the piggy bank is not active or any saving cannot be marked
     */
    public function markSeveral(PiggyBank $piggyBank, array $ids): Collection
    {
        return DB::transaction(function () use ($piggyBank, $ids) {
            $piggyBank = $this->lockActive($piggyBank);
            $savings = $this->pickedSavings($piggyBank, $ids, lock: true);

            foreach ($savings as $saving) {
                $this->mark($saving, $saving->amount);
            }

            $this->settleStatus($piggyBank);

            return $savings;
        });
    }

    /**
     * Mark a pending saving as saved with the given amount.
     *
     * Re-reads the saving under a lock and decides from that row, so a double submit cannot
     * record the money twice (#637). A saving that is already saved is left as it is.
     * Writes the linked scheduled_add row and keeps saved_amount only when the amount
     * differs from the planned one.
     *
     * @throws InvalidArgumentException When the saving was skipped or replaced
     */
    public function mark(ScheduledSaving $saving, string|float $amount): void
    {
        $saving = $this->lockCurrent($saving);

        if ($saving->status !== ScheduledSaving::STATUS_PENDING) {
            return;
        }

        $piggyBank = $saving->piggyBank;

        $piggyBank->transactions()->create([
            'scheduled_saving_id' => $saving->id,
            'user_id' => $piggyBank->user_id,
            'type' => 'scheduled_add',
            'amount' => $amount,
            'note' => 'Scheduled saving marked as saved',
            'scheduled_for' => $saving->saving_date,
        ]);

        $updateData = ['status' => ScheduledSaving::STATUS_SAVED];

        // Use epsilon comparison to handle floating point precision
        if (abs($amount - $saving->amount) > 0.001) {
            $updateData['saved_amount'] = $amount;
        }

        $saving->update($updateData);
    }

    /**
     * Mark a saved saving as pending again, reversing what was saved.
     *
     * Re-reads the saving under a lock, as mark() does. A saving that is already pending is
     * left as it is. The reversal uses saved_amount when the saving was marked with a
     * different amount, otherwise the given amount.
     *
     * @throws InvalidArgumentException When the saving was skipped or replaced
     */
    public function unmark(ScheduledSaving $saving, string|float $amount): void
    {
        $saving = $this->lockCurrent($saving);

        if ($saving->status !== ScheduledSaving::STATUS_SAVED) {
            return;
        }

        $piggyBank = $saving->piggyBank;
        $amountToReverse = $saving->saved_amount ?? $amount;

        $piggyBank->transactions()->create([
            'scheduled_saving_id' => $saving->id,
            'user_id' => $piggyBank->user_id,
            'type' => 'scheduled_add',
            'amount' => -1 * $amountToReverse,
            'note' => 'Scheduled saving unmarked as saved',
            'scheduled_for' => $saving->saving_date,
        ]);

        $saving->update([
            'status' => ScheduledSaving::STATUS_PENDING,
            'saved_amount' => null,
        ]);
    }

    /**
     * Mark an active piggy bank done when nothing is left to save.
     *
     * Every way of moving money on a scheduled piggy bank ends here. It runs only on an
     * active piggy bank, so it can never reactivate a paused, cancelled or done one (#469).
     * The app decides the completion, so its event is a System one (#472).
     */
    public function settleStatus(PiggyBank $piggyBank): void
    {
        $remainingAmount = $piggyBank->remaining_amount;

        if ($piggyBank->status !== 'active' || $remainingAmount > 0) {
            return;
        }

        DB::transaction(function () use ($piggyBank, $remainingAmount) {
            $update = ['status' => 'done'];
            if (! $piggyBank->actual_completed_at) {
                $update['actual_completed_at'] = now();
            }
            $piggyBank->update($update);

            $this->events->record(
                $piggyBank,
                PiggyBankEventType::Completed,
                ['status' => 'active'],
                ['status' => 'done'],
                ['balance' => $piggyBank->balance, 'goal' => $piggyBank->current_goal, 'remaining_amount' => $remainingAmount],
                actorType: PiggyBankEventActor::System,
            );
        });
    }

    /**
     * Re-read the saving under a lock, refusing one that was skipped or replaced.
     *
     * Only a tab opened before the skip (#572) or the recalculation still offers it. Ticking
     * a skipped saving would record a status with no money behind it, and ticking a replaced
     * one would record money against a saving the page no longer lists.
     *
     * @throws InvalidArgumentException When the saving was skipped or replaced
     */
    private function lockCurrent(ScheduledSaving $saving): ScheduledSaving
    {
        $saving = ScheduledSaving::whereKey($saving->id)->lockForUpdate()->firstOrFail();

        if ($saving->status === ScheduledSaving::STATUS_SKIPPED) {
            throw new InvalidArgumentException(__('saving_already_skipped'));
        }

        if ($saving->archived) {
            throw new InvalidArgumentException(__('saving_replaced'));
        }

        return $saving;
    }
}

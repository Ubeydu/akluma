<?php

namespace App\Services;

use App\Enums\StatisticsPeriod;
use App\Helpers\TimezoneHelper;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Every query on the Statistics page (#657): money put in, taken out and left in closed
 * goals, per period and per currency.
 *
 * The ledger is read once and counted in PHP rather than grouped in SQL, for two reasons.
 * Period boundaries are the user's local midnights, and Carbon::setTestNow() (the local
 * Test Tools clock) must move them, which MySQL's clock cannot see. And netting an untick
 * against its saving needs every row of that saving, including rows outside the range
 * being shown. One user's ledger is a few hundred rows at most.
 *
 * Amounts are summed as integer cents: decimal(12,2) and the app's currencies have at most
 * two decimals, so cents are exact where float sums are not.
 */
class StatisticsService
{
    public const WEEKS_SHOWN = 12;

    /**
     * The only statuses the page counts, in the service and in the filter alike. A piggy bank
     * in any other status, such as a future "deleted", is left out entirely, as if it were gone.
     */
    public const COUNTED_STATUSES = ['active', 'paused', 'done', 'cancelled'];

    /**
     * The charts for one period view, plus the years the year picker offers.
     *
     * @param  array<int>|null  $piggyBankIds  null for every piggy bank; ids the user does not own are ignored
     * @return array{year: int, years: array<int>, charts: Collection<int, array{currency: string, buckets: array<int, array{start: Carbon, in: float, out: float, net: float, closed: float, closed_count: int}>, totals: array{in: float, out: float, net: float, closed: float, closed_count: int}, current: array{in: float, out: float, net: float, closed: float, closed_count: int}, previous: array{in: float, out: float, net: float, closed: float, closed_count: int}}>}
     */
    public function build(User $user, StatisticsPeriod $period, ?int $year, ?array $piggyBankIds): array
    {
        $timezone = TimezoneHelper::normalizeOrUtc($user->timezone);

        return $this->chartsFrom($this->movements($user, $piggyBankIds, $timezone), $period, $year, TimezoneHelper::localNow($user->timezone));
    }

    /**
     * The guest page's charts: one USD card built from fixed example movements, counted by
     * the same code as a real ledger, so the example obeys every rule the real page does.
     * The movements are placed relative to today, so the example always looks current.
     *
     * @return array{year: int, years: array<int>, charts: Collection<int, array<string, mixed>>}
     */
    public function example(StatisticsPeriod $period): array
    {
        $now = TimezoneHelper::localNow(null);

        return $this->chartsFrom($this->exampleMovements($now), $period, null, $now);
    }

    /**
     * Sixty weeks of example saving, one deposit a week counted back from now, so the
     * current and previous week, month and year always have money in them. A few weeks also
     * take money out, and one closes a goal with money in it. Amounts are in cents.
     *
     * @return Collection<int, array{currency: string, kind: string, cents: int, at: Carbon}>
     */
    private function exampleMovements(Carbon $now): Collection
    {
        $deposits = [4000, 2500, 6000, 3500, 5000, 3000, 4500, 5500];
        $withdrawals = [3 => 6000, 9 => 12000, 20 => 8000, 41 => 5000];
        $closings = [12 => 60000];
        $movements = collect();

        foreach (range(0, 59) as $weeksBack) {
            // Half an hour before now, so this week's deposit is never in the future.
            $at = $now->copy()->subWeeks($weeksBack)->subMinutes(30);
            $movements->push(['currency' => 'USD', 'kind' => 'in', 'cents' => $deposits[$weeksBack % count($deposits)], 'at' => $at]);

            if (isset($withdrawals[$weeksBack])) {
                $movements->push(['currency' => 'USD', 'kind' => 'out', 'cents' => $withdrawals[$weeksBack], 'at' => $at->copy()->subDays(2)]);
            }
            if (isset($closings[$weeksBack])) {
                $movements->push(['currency' => 'USD', 'kind' => 'closed', 'cents' => $closings[$weeksBack], 'at' => $at->copy()->subDays(1)]);
            }
        }

        return $movements;
    }

    /**
     * @param  Collection<int, array{currency: string, kind: string, cents: int, at: Carbon}>  $movements
     * @return array{year: int, years: array<int>, charts: Collection<int, array<string, mixed>>}
     */
    private function chartsFrom(Collection $movements, StatisticsPeriod $period, ?int $year, Carbon $now): array
    {
        $firstYear = $movements->isEmpty() ? $now->year : min($movements->min(fn (array $movement) => $movement['at']->year), $now->year);
        $years = range($now->year, $firstYear);
        $year = in_array($year, $years, true) ? $year : $now->year;

        $ranges = $this->ranges($period, $year, $firstYear, $now);
        [$current, $previous] = $this->currentAndPrevious($period, $now);

        $charts = $movements->groupBy('currency')
            ->map(function (Collection $currencyMovements, string $currency) use ($ranges, $current, $previous) {
                $buckets = array_map(
                    fn (array $range) => ['start' => $range[0]] + $this->sum($currencyMovements, $range[0], $range[1]),
                    $ranges,
                );

                return [
                    'currency' => $currency,
                    'buckets' => $buckets,
                    'totals' => $this->sum($currencyMovements, $ranges[0][0], end($ranges)[1]),
                    'current' => $this->sum($currencyMovements, $current[0], $current[1]),
                    'previous' => $this->sum($currencyMovements, $previous[0], $previous[1]),
                ];
            })
            ->sortBy('currency')
            ->values();

        return ['year' => $year, 'years' => $years, 'charts' => $charts];
    }

    /**
     * Every money movement in the chosen piggy banks, dated in the user's timezone.
     *
     * - starting_amount and manual_add rows are money put in.
     * - manual_withdraw rows are money taken out, the classic Empty button included.
     * - scheduled_add rows linked to a saving are netted per saving, so a tick and its untick
     *   cancel out instead of the untick reading as money taken out. A saving's net counts
     *   once, at its latest positive row, which handles mark, unmark, re-mark. A net below
     *   zero (unmark reverses an amount the browser sent) lowers money put in, so put in
     *   minus taken out still equals the balance.
     * - Unlinked scheduled_add rows, written before #467, cannot be matched to their tick,
     *   so each counts as put in at its own date, a negative one lowering it.
     * - Only rows the user made count, in piggy banks they own, have joined or have moved
     *   money in (#576).
     * - A done or cancelled piggy bank adds one "closed" movement: its balance, at the date it
     *   was closed. Nothing moves after a goal closes, so today's balance is the balance it
     *   closed with. A goal closed with nothing in it (Empty) or with no date (cancelled
     *   before #607) adds none.
     *
     * @param  array<int>|null  $piggyBankIds
     * @return Collection<int, array{currency: string, kind: string, cents: int, at: Carbon}>
     */
    public function movements(User $user, ?array $piggyBankIds, string $timezone): Collection
    {
        $piggyBanks = PiggyBank::query()
            ->ownedJoinedOrMovedBy($user)
            ->whereIn('status', self::COUNTED_STATUSES)
            ->when($piggyBankIds !== null, fn ($query) => $query->whereIn('id', $piggyBankIds))
            ->get(['id', 'user_id', 'currency', 'status', 'actual_completed_at', 'cancelled_at', 'shared_at'])
            ->keyBy('id');

        // Only the money the user moved (#576). Until shared piggy banks, every row carried
        // its owner's id, so this is every row of the user's own piggy banks, as before.
        $rows = PiggyBankTransaction::query()
            ->whereIn('piggy_bank_id', $piggyBanks->keys())
            ->where('user_id', $user->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'piggy_bank_id', 'scheduled_saving_id', 'type', 'amount', 'created_at']);

        $movement = fn (PiggyBankTransaction $row, string $kind, int $cents) => [
            'currency' => $piggyBanks[$row->piggy_bank_id]->currency,
            'kind' => $kind,
            'cents' => $cents,
            'at' => $row->created_at->copy()->setTimezone($timezone),
        ];

        $linkedSavings = $rows->filter(fn (PiggyBankTransaction $row) => $row->type === 'scheduled_add' && $row->scheduled_saving_id !== null);

        $movements = $rows->diffKeys($linkedSavings)
            ->map(fn (PiggyBankTransaction $row) => $row->type === 'manual_withdraw'
                ? $movement($row, 'out', -$this->cents($row->amount))
                : $movement($row, 'in', $this->cents($row->amount)));

        $netSavings = $linkedSavings->groupBy('scheduled_saving_id')
            ->map(function (Collection $savingRows) use ($movement) {
                $net = $savingRows->sum(fn (PiggyBankTransaction $row) => $this->cents($row->amount));
                $datedBy = $savingRows->last(fn (PiggyBankTransaction $row) => $this->cents($row->amount) > 0) ?? $savingRows->last();

                return $net === 0 ? null : $movement($datedBy, 'in', $net);
            })
            ->filter();

        $balances = $rows->groupBy('piggy_bank_id')
            ->map(fn (Collection $piggyBankRows) => $piggyBankRows->sum(fn (PiggyBankTransaction $row) => $this->cents($row->amount)));

        $closings = $piggyBanks
            ->map(function (PiggyBank $piggyBank) use ($balances, $timezone, $user) {
                // Only the user's own piggy banks that were never shared (#576): one person's
                // share of a closed shared pot can fall below zero. In such a piggy bank every
                // row is the owner's, so the user's rows are its whole balance.
                if ($piggyBank->user_id !== $user->id || $piggyBank->isShared()) {
                    return null;
                }

                $closedAt = match ($piggyBank->status) {
                    'done' => $piggyBank->actual_completed_at,
                    'cancelled' => $piggyBank->cancelled_at,
                    default => null,
                };
                $balance = $balances[$piggyBank->id] ?? 0;

                if ($closedAt === null || $balance <= 0) {
                    return null;
                }

                return [
                    'currency' => $piggyBank->currency,
                    'kind' => 'closed',
                    'cents' => $balance,
                    'at' => $closedAt->copy()->setTimezone($timezone),
                ];
            })
            ->filter();

        return $movements->values()
            ->concat($netSavings->values())
            ->concat($closings->values());
    }

    /**
     * The buckets one chart shows, each as [start, end) in the user's timezone.
     *
     * Month: the twelve months of $year. Week: the last twelve weeks, Monday to Sunday,
     * ending with the current one. Year: every year from the first movement to now.
     *
     * @return array<int, array{0: Carbon, 1: Carbon}>
     */
    private function ranges(StatisticsPeriod $period, int $year, int $firstYear, Carbon $now): array
    {
        return match ($period) {
            StatisticsPeriod::Week => array_map(function (int $weeksBack) use ($now) {
                $start = $now->copy()->startOfWeek(Carbon::MONDAY)->subWeeks($weeksBack);

                return [$start, $start->copy()->addWeek()];
            }, range(self::WEEKS_SHOWN - 1, 0)),
            StatisticsPeriod::Year => array_map(function (int $eachYear) use ($now) {
                $start = $now->copy()->setDate($eachYear, 1, 1)->startOfDay();

                return [$start, $start->copy()->addYear()];
            }, range($firstYear, $now->year)),
            StatisticsPeriod::Month => array_map(function (int $month) use ($year, $now) {
                $start = $now->copy()->setDate($year, $month, 1)->startOfDay();

                return [$start, $start->copy()->addMonth()];
            }, range(1, 12)),
        };
    }

    /**
     * The current period and the one before it, for the summary line. Always the current
     * one, even while the month view shows an earlier year.
     *
     * @return array{0: array{0: Carbon, 1: Carbon}, 1: array{0: Carbon, 1: Carbon}}
     */
    private function currentAndPrevious(StatisticsPeriod $period, Carbon $now): array
    {
        $start = match ($period) {
            StatisticsPeriod::Week => $now->copy()->startOfWeek(Carbon::MONDAY),
            StatisticsPeriod::Month => $now->copy()->startOfMonth(),
            StatisticsPeriod::Year => $now->copy()->startOfYear(),
        };
        $unit = $period->value;

        return [
            [$start, $start->copy()->add(1, $unit)],
            [$start->copy()->sub(1, $unit), $start],
        ];
    }

    /**
     * @param  Collection<int, array{currency: string, kind: string, cents: int, at: Carbon}>  $movements
     * @return array{in: float, out: float, net: float, closed: float, closed_count: int}
     */
    private function sum(Collection $movements, Carbon $start, Carbon $end): array
    {
        $inRange = $movements->filter(fn (array $movement) => $movement['at']->gte($start) && $movement['at']->lt($end));
        $closed = $inRange->where('kind', 'closed');
        $in = $inRange->where('kind', 'in')->sum('cents');
        $out = $inRange->where('kind', 'out')->sum('cents');

        // Net is put in minus taken out. Closed goals stay out of it: closing moves no money.
        return [
            'in' => $in / 100,
            'out' => $out / 100,
            'net' => ($in - $out) / 100,
            'closed' => $closed->sum('cents') / 100,
            'closed_count' => $closed->count(),
        ];
    }

    private function cents(string|float $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}

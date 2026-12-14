<?php

namespace App\Services;

use App\Models\Cohort;
use App\Models\CohortEntry;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Models\UserActivityDay;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Owns every number the admin panel shows (#726), the way DashboardStatsService owns the
 * user dashboard's. Pages and emails call it and never query the tables themselves, so a
 * definition such as "organic" or "active" is written once.
 *
 * Every behavioural number counts organic users only: not an admin and not flagged with
 * excluded_from_metrics. The account housekeeping counts (admins, suspended, excluded)
 * are the one exception, because they describe accounts rather than behaviour.
 *
 * Cohorts stay outside this service on purpose. A cohort is a hand-picked email list,
 * mostly the Play testers this exclusion removes, so CohortController keeps its own queries.
 *
 * Date boundaries are computed in PHP, never in SQL, so the Test Tools clock applies.
 */
class AdminMetricsService
{
    /**
     * How many days after signing up a first saving still counts as starting.
     */
    private const START_DAYS = 7;

    /**
     * Keep judges scheduled savings due between 37 and 7 days before the measuring date:
     * a 30-day window, with a 7-day grace so a weekly ticker is never counted as behind.
     */
    private const KEEP_WINDOW_DAYS = 30;

    private const KEEP_GRACE_DAYS = 7;

    /**
     * A classic piggy bank is kept up with at least one saving in this many days.
     */
    private const CLASSIC_KEPT_UP_DAYS = 90;

    /**
     * user_activity_days starts on the production deploy of #434; nothing earlier exists.
     */
    public const ACTIVITY_START = '2026-08-03';

    /**
     * How far apart the Keep figure and its comparison are measured.
     */
    private const KEEP_COMPARISON_DAYS = 30;

    /**
     * Finish compares piggy banks that ended in the last 30 days with the 30 days before.
     */
    private const FINISH_PERIOD_DAYS = 30;

    /**
     * The goal a piggy bank's peak balance is held against, as PiggyBank::current_goal reads it.
     */
    private const GOAL_SQL = "CASE WHEN piggy_banks.type = 'classic' THEN piggy_banks.classic_target ELSE COALESCE(piggy_banks.uptodate_final_total, piggy_banks.final_total) END";

    /**
     * When a piggy bank ended: actual_completed_at for done, cancelled_at for cancelled.
     */
    private const ENDED_AT_SQL = "CASE WHEN piggy_banks.status = 'done' THEN piggy_banks.actual_completed_at ELSE piggy_banks.cancelled_at END";

    /**
     * Users whose behaviour the admin numbers describe.
     *
     * @return Builder<User>
     */
    public function organicUsers(): Builder
    {
        return User::query()
            ->where('is_admin', false)
            ->where('excluded_from_metrics', false);
    }

    /**
     * Account counts for the Stats page. Only organic and new_this_month are organic;
     * admins, suspended and excluded count every account.
     *
     * @return array{organic: int, new_this_month: int, admins: int, suspended: int, excluded: int}
     */
    public function accountCounts(): array
    {
        return [
            'organic' => $this->organicUsers()->count(),
            'new_this_month' => $this->organicUsers()
                ->where('created_at', '>=', now()->startOfMonth())
                ->count(),
            'admins' => User::where('is_admin', true)->count(),
            'suspended' => User::whereNotNull('suspended_at')->count(),
            'excluded' => User::where('excluded_from_metrics', true)->count(),
        ];
    }

    /**
     * @return array{total: int, active: int, scheduled_savings: int}
     */
    public function piggyBankCounts(): array
    {
        $organicPiggyBanks = fn () => PiggyBank::query()->whereIn('user_id', $this->organicUserIds());

        return [
            'total' => $organicPiggyBanks()->count(),
            'active' => $organicPiggyBanks()->where('status', 'active')->count(),
            'scheduled_savings' => ScheduledSaving::query()
                ->whereIn('piggy_bank_id', $organicPiggyBanks()->select('id'))
                ->count(),
        ];
    }

    /**
     * Distinct organic users with an activity row in the last 7, 14 and 30 days, today included.
     * Activity is row existence, never flag truth (engagement-capture-internals.md).
     *
     * @return array{d7: int, d14: int, d30: int}
     */
    public function activeUsers(): array
    {
        $row = $this->organicActivityDays()->selectRaw(
            'COUNT(DISTINCT CASE WHEN date >= ? THEN user_id END) as d7,
             COUNT(DISTINCT CASE WHEN date >= ? THEN user_id END) as d14,
             COUNT(DISTINCT user_id) as d30',
            [$this->activityWindowStart(7), $this->activityWindowStart(14)]
        )->where('date', '>=', $this->activityWindowStart(30))->first();

        return [
            'd7' => (int) $row->d7,
            'd14' => (int) $row->d14,
            'd30' => (int) $row->d30,
        ];
    }

    /**
     * The first date of an N-day activity window that ends today, as a date string.
     *
     * The one definition of "active" in the admin (#726): a user was active in the last N
     * days when a user_activity_days row exists on or after this date. The Stats cards,
     * the Users list's Active 30d column, its Inactivity filter and the user detail
     * calendar all read it. Rows carry the user's local date while today is the app clock's,
     * so a user can sit a day either side of a window's edge.
     */
    public function activityWindowStart(int $days): string
    {
        return now()->subDays($days - 1)->toDateString();
    }

    /**
     * Every user (organic or not) with an activity row in the last N days, today included.
     * The Users list's Inactivity filter is its complement, so a user with no row at all
     * counts as inactive.
     *
     * @return Builder<User>
     */
    public function activeUsersSince(int $days): Builder
    {
        return User::query()->whereHas('activityDays', fn ($query) => $query
            ->where('date', '>=', $this->activityWindowStart($days)));
    }

    /**
     * Measured on-screen seconds of organic users since capture began, split by source.
     *
     * @return array{app_seconds: int, web_seconds: int}
     */
    public function timeSplit(): array
    {
        $row = $this->organicActivityDays()->selectRaw(
            'COALESCE(SUM(seconds_via_app), 0) as app_seconds,
             COALESCE(SUM(seconds_via_web), 0) as web_seconds'
        )->first();

        return [
            'app_seconds' => (int) $row->app_seconds,
            'web_seconds' => (int) $row->web_seconds,
        ];
    }

    /**
     * Organic signups per day for the last 14 days, oldest first, zero-filled.
     *
     * @return Collection<int, array{label: string, count: int}>
     */
    public function registrationsTrend(): Collection
    {
        $registrationsByDay = $this->organicUsers()
            ->selectRaw('DATE(created_at) as day, COUNT(*) as registrations')
            ->where('created_at', '>=', now()->subDays(13)->startOfDay())
            ->groupBy('day')
            ->pluck('registrations', 'day');

        return collect(range(13, 0))->map(fn (int $daysAgo) => [
            'label' => now()->subDays($daysAgo)->format('M j'),
            'count' => (int) $registrationsByDay->get(now()->subDays($daysAgo)->toDateString(), 0),
        ]);
    }

    /**
     * Arrive: organic signups in the last full Monday-to-Sunday week and the week before,
     * split by how each account was created. NULL registration_method is "unknown"
     * (#592 backfilled only the certain cases). Visitors and conversion live in Plausible.
     *
     * @return array{current: array{start: Carbon, end: Carbon, total: int, by_method: array<string, int>}, previous: array{start: Carbon, end: Carbon, total: int, by_method: array<string, int>}}
     */
    public function arrive(): array
    {
        $start = now()->startOfWeek()->subWeek();

        return [
            'current' => $this->signupsInWeek($start),
            'previous' => $this->signupsInWeek($start->copy()->subWeek()),
        ];
    }

    /**
     * Start: of the organic signups in the latest week whose signups are all at least
     * 7 days old, how many created a piggy bank and how many made a first saving within
     * 7 days of signing up, against the week before. Both share the signups as their base,
     * so "never created one" and "created one but saved nothing" stay apart (owner,
     * 2026-10-14). Judging only complete weeks keeps the figure fixed all week.
     *
     * @return array{current: array{start: Carbon, end: Carbon, signups: int, created: int, started: int}, previous: array{start: Carbon, end: Carbon, signups: int, created: int, started: int}}
     */
    public function start(): array
    {
        $start = $this->latestJudgeableWeekStart();

        return [
            'current' => $this->startedInWeek($start),
            'previous' => $this->startedInWeek($start->copy()->subWeek()),
        ];
    }

    /**
     * The Monday of the latest week whose last signup is at least 7 days old.
     */
    public function latestJudgeableWeekStart(): Carbon
    {
        return now()->subDays(self::START_DAYS)->startOfWeek()->subWeek();
    }

    /**
     * Organic users who signed up in [from, to) and had a piggy bank within 7 days of it.
     * A piggy bank made as a guest before signing up counts, since its created_at is earlier.
     *
     * @return Builder<User>
     */
    public function createdUsers(Carbon $from, Carbon $to): Builder
    {
        return $this->signedUpUsers($from, $to)->whereExists(fn ($query) => $query
            ->from('piggy_banks')
            ->whereColumn('piggy_banks.user_id', 'users.id')
            ->whereRaw('piggy_banks.created_at <= DATE_ADD(users.created_at, INTERVAL ? DAY)', [self::START_DAYS]));
    }

    /**
     * Organic users who signed up in [from, to) and made a first saving within 7 days.
     *
     * A saving is a positive manual_add or a scheduled_add, with the scheduled_add rows of
     * one saving netted, because an untick writes a negative row beside the tick
     * (money-ledger-internals.md). Rows from before #467 carry no scheduled_saving_id and
     * are judged one by one. starting_amount never counts. The 7 days are measured from
     * each user's own created_at, which is a column comparison rather than a boundary
     * read from the SQL clock.
     *
     * @return Builder<User>
     */
    public function startedUsers(Carbon $from, Carbon $to): Builder
    {
        $withinStartDays = fn ($query) => $query
            ->whereColumn('piggy_bank_transactions.user_id', 'users.id')
            ->whereRaw('piggy_bank_transactions.created_at <= DATE_ADD(users.created_at, INTERVAL ? DAY)', [self::START_DAYS]);

        return $this->signedUpUsers($from, $to)->where(function ($query) use ($withinStartDays) {
            $query->whereExists(fn ($manual) => $withinStartDays($manual->from('piggy_bank_transactions'))
                ->where('type', 'manual_add')
                ->where('amount', '>', 0))
                ->orWhereExists(fn ($scheduled) => $withinStartDays($scheduled->from('piggy_bank_transactions'))
                    ->selectRaw('1')
                    ->where('type', 'scheduled_add')
                    ->groupByRaw('scheduled_saving_id, CASE WHEN scheduled_saving_id IS NULL THEN id END')
                    ->havingRaw('SUM(amount) > 0'));
        });
    }

    /**
     * Keep: scheduled piggy banks on track against their own plan and classic piggy banks
     * kept up in 90 days, as of now and as of 30 days earlier. Counts piggy banks, not users.
     *
     * @return array{current: array{measured_at: Carbon, on_track: int, behind: int, nothing_due: int, kept_up: int, classic: int}, previous: array{measured_at: Carbon, on_track: int, behind: int, nothing_due: int, kept_up: int, classic: int}}
     */
    public function keep(): array
    {
        return [
            'current' => $this->keepAsOf(now()),
            'previous' => $this->keepAsOf(now()->subDays(self::KEEP_COMPARISON_DAYS)),
        ];
    }

    /**
     * Scheduled piggy banks of organic users that Keep judges at the measuring date.
     *
     * Active banks only, since paused, done and cancelled ones are not judged. Status keeps
     * no history, so for a past date a bank that is done or cancelled now still counts if
     * it ended after that date; a paused bank has no pause date and is left out.
     *
     * @return Builder<PiggyBank>
     */
    public function judgedScheduledPiggyBanks(Carbon $measuredAt): Builder
    {
        return $this->judgedPiggyBanks($measuredAt)->where('type', 'scheduled');
    }

    /**
     * Scheduled piggy banks with a saving due in the window and every one of them saved
     * or skipped by the measuring date.
     *
     * @return Builder<PiggyBank>
     */
    public function onTrackPiggyBanks(Carbon $measuredAt): Builder
    {
        return $this->judgedScheduledPiggyBanks($measuredAt)
            ->whereHas('scheduledSavings', fn ($query) => $this->dueSavings($query, $measuredAt))
            ->whereDoesntHave('scheduledSavings', fn ($query) => $this->unhandledSavings($query, $measuredAt));
    }

    /**
     * Scheduled piggy banks that Keep judges with at least one saving due in the window.
     *
     * @return Builder<PiggyBank>
     */
    public function withDuePiggyBanks(Carbon $measuredAt): Builder
    {
        return $this->judgedScheduledPiggyBanks($measuredAt)
            ->whereHas('scheduledSavings', fn ($query) => $this->dueSavings($query, $measuredAt));
    }

    /**
     * Scheduled piggy banks that Keep judges with no saving due in the window.
     *
     * @return Builder<PiggyBank>
     */
    public function nothingDuePiggyBanks(Carbon $measuredAt): Builder
    {
        return $this->judgedScheduledPiggyBanks($measuredAt)
            ->whereDoesntHave('scheduledSavings', fn ($query) => $this->dueSavings($query, $measuredAt));
    }

    /**
     * Classic piggy banks of organic users that Keep judges at the measuring date.
     *
     * @return Builder<PiggyBank>
     */
    public function judgedClassicPiggyBanks(Carbon $measuredAt): Builder
    {
        return $this->judgedPiggyBanks($measuredAt)->where('type', 'classic');
    }

    /**
     * Piggy banks on track or kept up: what the Users list's "Keeping up" badge reads.
     *
     * @return Builder<PiggyBank>
     */
    public function keepingUpPiggyBanks(Carbon $measuredAt): Builder
    {
        return PiggyBank::query()->where(fn ($query) => $query
            ->whereIn('piggy_banks.id', $this->onTrackPiggyBanks($measuredAt)->select('piggy_banks.id'))
            ->orWhereIn('piggy_banks.id', $this->keptUpPiggyBanks($measuredAt)->select('piggy_banks.id')));
    }

    /**
     * Classic piggy banks of organic users with a saving in the 90 days up to the measuring
     * date. Banks with a #680 reminder follow the same rule (owner, 2026-10-13).
     *
     * @return Builder<PiggyBank>
     */
    public function keptUpPiggyBanks(Carbon $measuredAt): Builder
    {
        return $this->judgedClassicPiggyBanks($measuredAt)
            ->whereHas('transactions', fn ($query) => $query
                ->whereIn('type', ['manual_add', 'scheduled_add'])
                ->where('amount', '>', 0)
                ->where('created_at', '>', $measuredAt->copy()->subDays(self::CLASSIC_KEPT_UP_DAYS))
                ->where('created_at', '<=', $measuredAt));
    }

    /**
     * Retention: of each organic signup month from August 2026, how many have an activity
     * row in the following month. The newest row's following month may still be running.
     *
     * @return Collection<int, array{month: Carbon, signups: int, retained: int, complete: bool}>
     */
    public function retentionByMonth(): Collection
    {
        $months = collect();
        $month = Carbon::parse(self::ACTIVITY_START)->startOfMonth();
        $lastSignupMonth = now()->startOfMonth()->subMonth();

        while ($month->lte($lastSignupMonth)) {
            $next = $month->copy()->addMonth();

            $months->push([
                'month' => $month->copy(),
                'signups' => $this->signedUpUsers($month, $next)->count(),
                'retained' => $this->retainedUsers($month)->count(),
                'complete' => $next->copy()->addMonth()->lte(now()),
            ]);
            $month = $next;
        }

        return $months->reverse()->values();
    }

    /**
     * Organic users who signed up in [from, to).
     *
     * @return Builder<User>
     */
    public function signedUpUsers(Carbon $from, Carbon $to): Builder
    {
        return $this->organicUsers()
            ->where('users.created_at', '>=', $from)
            ->where('users.created_at', '<', $to);
    }

    /**
     * Organic users who signed up in the given month and have an activity row in the next.
     *
     * @return Builder<User>
     */
    public function retainedUsers(Carbon $month): Builder
    {
        $next = $month->copy()->startOfMonth()->addMonth();

        return $this->signedUpUsers($month->copy()->startOfMonth(), $next)
            ->whereHas('activityDays', fn ($query) => $query
                ->where('date', '>=', $next->toDateString())
                ->where('date', '<', $next->copy()->addMonth()->toDateString()));
    }

    /**
     * Finish: of the piggy banks that ended in the last 30 days, how many reached their goal,
     * how many were marked done short of it and how many were cancelled, against the 30 days
     * before, plus all time. The rate divides by every ended bank, cancelled ones included,
     * so given-up goals pull it down (owner, 2026-10-14). A bank cancelled before #470 has no
     * cancelled_at and appears only in the all-time figure.
     *
     * @return array{current: array{ended: int, reached: int, done_short: int, cancelled: int}, previous: array{ended: int, reached: int, done_short: int, cancelled: int}, all_time: array{ended: int, reached: int, done_short: int, cancelled: int}}
     */
    public function finish(): array
    {
        return [
            'current' => $this->finishCounts(...$this->finishPeriod('current')),
            'previous' => $this->finishCounts(...$this->finishPeriod('previous')),
            'all_time' => $this->finishCounts(...$this->finishPeriod('all')),
        ];
    }

    /**
     * Ended piggy banks (done or cancelled) of organic users that have a goal, with the
     * peak balance their ledger ever reached as peak_balance. Classic banks without a
     * target are left out.
     *
     * @return Builder<PiggyBank>
     */
    public function endedPiggyBanks(?Carbon $from = null, ?Carbon $to = null): Builder
    {
        return PiggyBank::query()
            ->select('piggy_banks.*')
            ->selectRaw('COALESCE(peaks.peak_balance, 0) as peak_balance')
            ->leftJoinSub($this->peakBalances(), 'peaks', 'peaks.piggy_bank_id', '=', 'piggy_banks.id')
            ->whereIn('piggy_banks.user_id', $this->organicUserIds())
            ->whereIn('piggy_banks.status', ['done', 'cancelled'])
            ->whereRaw('('.self::GOAL_SQL.') IS NOT NULL')
            ->when($from, fn ($query) => $query->whereRaw('('.self::ENDED_AT_SQL.') > ?', [$from]))
            ->when($to, fn ($query) => $query->whereRaw('('.self::ENDED_AT_SQL.') <= ?', [$to]));
    }

    /**
     * Piggy banks marked done whose peak balance met their goal.
     *
     * The peak, not the current balance, because #594's Empty withdraws everything from a
     * classic bank and marks it done, leaving its balance at 0. A cancelled bank is never
     * reached, whatever its balance: the owner reads a cancel as a goal given up (2026-10-14).
     *
     * @return Builder<PiggyBank>
     */
    public function reachedPiggyBanks(?Carbon $from = null, ?Carbon $to = null): Builder
    {
        return $this->endedPiggyBanks($from, $to)
            ->where('piggy_banks.status', 'done')
            ->whereRaw('COALESCE(peaks.peak_balance, 0) >= ('.self::GOAL_SQL.')');
    }

    /**
     * Piggy banks marked done whose peak balance stayed below their goal.
     *
     * @return Builder<PiggyBank>
     */
    public function doneShortPiggyBanks(?Carbon $from = null, ?Carbon $to = null): Builder
    {
        return $this->endedPiggyBanks($from, $to)
            ->where('piggy_banks.status', 'done')
            ->whereRaw('COALESCE(peaks.peak_balance, 0) < ('.self::GOAL_SQL.')');
    }

    /**
     * Cancelled piggy banks, counted on their own as given up whatever their balance.
     *
     * @return Builder<PiggyBank>
     */
    public function cancelledPiggyBanks(?Carbon $from = null, ?Carbon $to = null): Builder
    {
        return $this->endedPiggyBanks($from, $to)->where('piggy_banks.status', 'cancelled');
    }

    /**
     * The [from, to] bounds of a Finish period: current, previous or all.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    public function finishPeriod(string $period): array
    {
        $periodStart = now()->subDays(self::FINISH_PERIOD_DAYS);

        return match ($period) {
            'current' => [$periodStart, now()],
            'previous' => [$periodStart->copy()->subDays(self::FINISH_PERIOD_DAYS), $periodStart],
            default => [null, null],
        };
    }

    /**
     * @return array{ended: int, reached: int, done_short: int, cancelled: int}
     */
    private function finishCounts(?Carbon $from, ?Carbon $to): array
    {
        return [
            'ended' => $this->endedPiggyBanks($from, $to)->count(),
            'reached' => $this->reachedPiggyBanks($from, $to)->count(),
            'done_short' => $this->doneShortPiggyBanks($from, $to)->count(),
            'cancelled' => $this->cancelledPiggyBanks($from, $to)->count(),
        ];
    }

    /**
     * The highest running ledger balance per piggy bank, in created_at, id order, computed
     * with a window function in one query rather than by loading models.
     */
    private function peakBalances(): QueryBuilder
    {
        $running = PiggyBankTransaction::query()
            ->selectRaw('piggy_bank_id, SUM(amount) OVER (PARTITION BY piggy_bank_id ORDER BY created_at, id) as running_balance')
            ->toBase();

        return DB::query()
            ->fromSub($running, 'running')
            ->selectRaw('piggy_bank_id, MAX(running_balance) as peak_balance')
            ->groupBy('piggy_bank_id');
    }

    /**
     * @return array{measured_at: Carbon, on_track: int, behind: int, nothing_due: int, kept_up: int, classic: int}
     */
    private function keepAsOf(Carbon $measuredAt): array
    {
        $onTrack = $this->onTrackPiggyBanks($measuredAt)->count();

        return [
            'measured_at' => $measuredAt,
            'on_track' => $onTrack,
            'behind' => $this->withDuePiggyBanks($measuredAt)->count() - $onTrack,
            'nothing_due' => $this->nothingDuePiggyBanks($measuredAt)->count(),
            'kept_up' => $this->keptUpPiggyBanks($measuredAt)->count(),
            'classic' => $this->judgedClassicPiggyBanks($measuredAt)->count(),
        ];
    }

    /**
     * @return Builder<PiggyBank>
     */
    private function judgedPiggyBanks(Carbon $measuredAt): Builder
    {
        return PiggyBank::query()
            ->whereIn('user_id', $this->organicUserIds())
            ->where('created_at', '<=', $measuredAt)
            ->where(fn ($query) => $query
                ->where('status', 'active')
                ->orWhere(fn ($done) => $done->where('status', 'done')->where('actual_completed_at', '>', $measuredAt))
                ->orWhere(fn ($cancelled) => $cancelled->where('status', 'cancelled')->where('cancelled_at', '>', $measuredAt)));
    }

    /**
     * Non-archived savings due between 37 and 7 days before the measuring date. Archived
     * savings are history left by a recalculation, not due savings.
     */
    private function dueSavings($query, Carbon $measuredAt)
    {
        return $query->active()
            ->where('saving_date', '>=', $measuredAt->copy()->subDays(self::KEEP_WINDOW_DAYS + self::KEEP_GRACE_DAYS)->toDateString())
            ->where('saving_date', '<=', $measuredAt->copy()->subDays(self::KEEP_GRACE_DAYS)->toDateString());
    }

    /**
     * Due savings neither skipped nor saved by the measuring date.
     *
     * Saved means the saving's scheduled_add rows, created by the measuring date, net to
     * more than zero, so a late tick is not credited to an earlier date. A saving ticked
     * before #467 has no linked row; one with status saved and no link at all counts as
     * saved, with its time unknown. A skip writes no ledger row, so it counts whenever it
     * happened.
     */
    private function unhandledSavings($query, Carbon $measuredAt)
    {
        return $this->dueSavings($query, $measuredAt)
            ->where('status', '!=', ScheduledSaving::STATUS_SKIPPED)
            ->whereRaw(
                '(SELECT COALESCE(SUM(amount), 0) FROM piggy_bank_transactions WHERE piggy_bank_transactions.scheduled_saving_id = scheduled_savings.id AND piggy_bank_transactions.created_at <= ?) <= 0',
                [$measuredAt]
            )
            ->where(fn ($unlinked) => $unlinked
                ->where('status', '!=', ScheduledSaving::STATUS_SAVED)
                ->orWhereExists(fn ($link) => $link->from('piggy_bank_transactions')
                    ->whereColumn('piggy_bank_transactions.scheduled_saving_id', 'scheduled_savings.id')));
    }

    /**
     * @return array{start: Carbon, end: Carbon, total: int, by_method: array<string, int>}
     */
    private function signupsInWeek(Carbon $start): array
    {
        $end = $start->copy()->addWeek();

        $counts = $this->organicUsers()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw('registration_method, COUNT(*) as signups')
            ->groupBy('registration_method')
            ->pluck('signups', 'registration_method');

        $byMethod = [
            User::REGISTRATION_GOOGLE => (int) $counts->get(User::REGISTRATION_GOOGLE, 0),
            User::REGISTRATION_PASSWORD => (int) $counts->get(User::REGISTRATION_PASSWORD, 0),
            User::REGISTRATION_EMAIL_CODE => (int) $counts->get(User::REGISTRATION_EMAIL_CODE, 0),
            'unknown' => (int) $counts->get('', 0),
        ];

        return [
            'start' => $start,
            'end' => $end,
            'total' => array_sum($byMethod),
            'by_method' => $byMethod,
        ];
    }

    /**
     * @return array{start: Carbon, end: Carbon, signups: int, created: int, started: int}
     */
    private function startedInWeek(Carbon $start): array
    {
        $end = $start->copy()->addWeek();

        return [
            'start' => $start,
            'end' => $end,
            'signups' => $this->signedUpUsers($start, $end)->count(),
            'created' => $this->createdUsers($start, $end)->count(),
            'started' => $this->startedUsers($start, $end)->count(),
        ];
    }

    /**
     * The users behind an overview step's headline number, for its one "See who" link
     * (owner, 2026-10-14: one link per cell, not one per number). Keep and Finish count
     * piggy banks, so their steps list the banks' owners, and the list can be shorter than
     * the number. Returns null for an unknown step or a missing week or month.
     *
     * @param  array{week: ?Carbon, month: ?Carbon, as_of: string, period: string}  $params
     * @return array{label: string, users: Builder<User>, counts_piggy_banks: bool}|null
     */
    public function stepFilter(?string $step, array $params): ?array
    {
        $measuredAt = $params['as_of'] === 'previous' ? now()->subDays(self::KEEP_COMPARISON_DAYS) : now();
        $asOf = ' as of '.$measuredAt->format('M j');
        [$from, $to] = $this->finishPeriod($params['period']);
        $period = match ($params['period']) {
            'current' => ' in the last 30 days',
            'previous' => ' in the 30 days before',
            default => ', all time',
        };
        $week = $params['week'];
        $weekLabel = $week ? $week->format('M j').' – '.$week->copy()->addDays(6)->format('M j') : '';
        $month = $params['month'];

        $users = fn (string $label, Builder $users) => ['label' => $label, 'users' => $users, 'counts_piggy_banks' => false];
        $owners = fn (string $label, Builder $piggyBanks) => [
            'label' => $label,
            'users' => $this->organicUsers()->whereIn('users.id', $piggyBanks->select('piggy_banks.user_id')),
            'counts_piggy_banks' => true,
        ];

        return match (true) {
            $step === 'signed_up' && $week !== null => $users("Signed up {$weekLabel}", $this->signedUpUsers($week, $week->copy()->addWeek())),
            $step === 'started' && $week !== null => $users("Signed up {$weekLabel} and started within 7 days", $this->startedUsers($week, $week->copy()->addWeek())),
            $step === 'keeping_up' => $owners('Keeping up: a scheduled piggy bank on track or a classic one with money in 90 days'.$asOf, $this->keepingUpPiggyBanks($measuredAt)),
            $step === 'reached' => $owners('Owners of a piggy bank that reached its goal'.$period, $this->reachedPiggyBanks($from, $to)),
            $step === 'retained' && $month !== null => $users('Signed up in '.$month->format('F Y').' and came back in '.$month->copy()->addMonth()->format('F'), $this->retainedUsers($month)),
            default => null,
        };
    }

    /**
     * The admin Users list: every account with its engagement columns, filtered and sorted.
     * Excluded accounts are hidden unless the filter says show or only; admins stay listed.
     *
     * keeping_up_bank_id is set when the user has a piggy bank keeping up today, for the badge.
     *
     * @param  array{search: ?string, cohort: ?Cohort, inactive: ?int, active_pb: ?string, moved_money: ?string, excluded: string, step: ?array{label: string, users: Builder<User>, counts_piggy_banks: bool}, sort: ?string, direction: string}  $filters
     * @return Builder<User>
     */
    public function userListQuery(array $filters): Builder
    {
        $activityCutoff = $this->activityWindowStart(30);
        $movedMoney = fn ($q) => $q->whereIn('type', ['manual_add', 'manual_withdraw', 'scheduled_add']);
        $activePiggyBank = fn ($q) => $q->where('status', 'active');

        return User::query()
            ->withCount([
                'piggyBanks',
                'piggyBanks as active_piggy_banks_count' => $activePiggyBank,
                'vaults',
                'piggyBanks as connected_piggy_banks_count' => fn ($q) => $q->whereNotNull('vault_id')->where('status', 'active'),
                'activityDays as active_days_30_count' => fn ($q) => $q->where('date', '>=', $activityCutoff),
            ])
            ->withMax(['activityDays as via_app_30_max' => fn ($q) => $q->where('date', '>=', $activityCutoff)], 'via_app')
            ->withMax(['activityDays as via_web_30_max' => fn ($q) => $q->where('date', '>=', $activityCutoff)], 'via_web')
            ->withSum(['activityDays as seconds_app_30_sum' => fn ($q) => $q->where('date', '>=', $activityCutoff)], 'seconds_via_app')
            ->withSum(['activityDays as seconds_web_30_sum' => fn ($q) => $q->where('date', '>=', $activityCutoff)], 'seconds_via_web')
            ->withExists([
                'piggyBanks as has_active_pb' => $activePiggyBank,
                'piggyBankTransactions as has_moved_money' => $movedMoney,
            ])
            ->addSelect(['keeping_up_bank_id' => $this->keepingUpPiggyBanks(now())
                ->whereColumn('piggy_banks.user_id', 'users.id')
                ->select('piggy_banks.id')
                ->limit(1)])
            ->when($filters['step'], fn ($query, array $step) => $query->whereIn('users.id', $step['users']->select('users.id')))
            ->when($filters['excluded'] === 'hide', fn ($query) => $query->where('excluded_from_metrics', false))
            ->when($filters['excluded'] === 'only', fn ($query) => $query->where('excluded_from_metrics', true))
            ->when($filters['search'], function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->when($filters['cohort'], function ($query, Cohort $cohort) {
                $query->whereIn('email', CohortEntry::query()
                    ->where('cohort_id', $cohort->id)
                    ->select('email'));
            })
            ->when($filters['inactive'], fn ($query, int $days) => $query
                ->whereNotIn('users.id', $this->activeUsersSince($days)->select('users.id')))
            ->when($filters['active_pb'], fn ($query, string $value) => $value === 'yes'
                ? $query->whereHas('piggyBanks', $activePiggyBank)
                : $query->whereDoesntHave('piggyBanks', $activePiggyBank))
            ->when($filters['moved_money'], fn ($query, string $value) => $value === 'yes'
                ? $query->whereHas('piggyBankTransactions', $movedMoney)
                : $query->whereDoesntHave('piggyBankTransactions', $movedMoney))
            ->when($filters['sort'] === 'last_seen',
                fn ($query) => $query->orderByRaw('last_seen_at IS NULL')->orderBy('last_seen_at', $filters['direction']))
            ->when($filters['sort'] === 'active_days',
                fn ($query) => $query->orderBy('active_days_30_count', $filters['direction']))
            ->latest();
    }

    /**
     * Account counts for the Users list header, following the list's Excluded filter so the
     * header matches what the list shows. hidden_excluded is how many the default view hides.
     *
     * @return array{total: int, active: int, hidden_excluded: int}
     */
    public function userListCounts(string $excluded): array
    {
        $counts = User::query()->selectRaw(
            'COUNT(*) as total,
             COUNT(CASE WHEN suspended_at IS NULL THEN 1 END) as active,
             COUNT(CASE WHEN excluded_from_metrics = 1 THEN 1 END) as excluded,
             COUNT(CASE WHEN excluded_from_metrics = 1 AND suspended_at IS NULL THEN 1 END) as excluded_active'
        )->first();

        return match ($excluded) {
            'only' => ['total' => (int) $counts->excluded, 'active' => (int) $counts->excluded_active, 'hidden_excluded' => 0],
            'show' => ['total' => (int) $counts->total, 'active' => (int) $counts->active, 'hidden_excluded' => 0],
            default => [
                'total' => (int) $counts->total - (int) $counts->excluded,
                'active' => (int) $counts->active - (int) $counts->excluded_active,
                'hidden_excluded' => (int) $counts->excluded,
            ],
        };
    }

    /**
     * Load one user's piggy bank, vault and lifetime activity totals for the admin detail page.
     * These describe a single account, so the organic rule does not apply.
     */
    public function loadUserTotals(User $user): User
    {
        $user->loadCount([
            'piggyBanks',
            'piggyBanks as active_piggy_banks_count' => fn ($q) => $q->where('status', 'active'),
            'vaults',
            'piggyBanks as connected_piggy_banks_count' => fn ($q) => $q->whereNotNull('vault_id')->where('status', 'active'),
            'activityDays as active_days_total_count',
        ]);
        $user->loadSum('activityDays as seconds_app_total_sum', 'seconds_via_app');
        $user->loadSum('activityDays as seconds_web_total_sum', 'seconds_via_web');

        return $user;
    }

    /**
     * One cell per day for the user's last 30 days, oldest first; day is null when no row exists.
     *
     * @return Collection<int, array{label: string, day: ?UserActivityDay}>
     */
    public function activityCalendar(User $user): Collection
    {
        $daysByDate = $user->activityDays()
            ->where('date', '>=', $this->activityWindowStart(30))
            ->get()
            ->keyBy(fn (UserActivityDay $day) => $day->date->toDateString());

        return collect(range(29, 0))
            ->map(function (int $daysAgo) use ($daysByDate) {
                $date = now()->subDays($daysAgo);

                return [
                    'label' => $date->format('M j'),
                    'day' => $daysByDate->get($date->toDateString()),
                ];
            });
    }

    /**
     * @return Builder<User>
     */
    private function organicUserIds(): Builder
    {
        return $this->organicUsers()->select('id');
    }

    /**
     * @return Builder<UserActivityDay>
     */
    private function organicActivityDays(): Builder
    {
        return UserActivityDay::query()->whereIn('user_id', $this->organicUserIds());
    }
}

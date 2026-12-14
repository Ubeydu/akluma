<?php

namespace App\Services;

use App\Helpers\TimezoneHelper;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class DashboardStatsService
{
    /**
     * How many rows any one dashboard list shows before collapsing the rest into a count.
     *
     * This is a readability number, not a data bound. Deliberately unrelated to
     * PiggyBank::MAX_ACTIVE_PIGGY_BANKS: that constant is a product decision about abuse
     * on a free tier and is expected to change, while how much a person can scan in one
     * card does not. Every list here is capped by this and reports what it withheld, so
     * raising, tiering or removing the piggy bank limit changes nothing on this page.
     */
    private const LIST_LIMIT = 6;

    /**
     * How long a piggy bank sits untouched before the dashboard mentions it.
     */
    private const QUIET_DAYS = 30;

    /**
     * Piggy banks with savings whose planned date has passed and which are still unmarked.
     *
     * This list is the only place these savings still surface. SendSavingReminders matches
     * saving_date against an exact day with no catch-up window, and RetryFailedReminders
     * gates on a failed delivery attempt, so a reminder that arrived and was simply never
     * acted on is never mentioned again.
     *
     * One row per piggy bank rather than one per saving. Listing savings let a single
     * piggy bank on a frequent schedule consume every slot, which hid other piggy banks
     * that also needed attention behind an overflow count that did not name them. That is
     * the dashboard being wrong rather than merely crowded. Grouping makes it structurally
     * impossible: one piggy bank is one row whatever its schedule. The per-saving detail
     * lives on the piggy bank's own schedule, which each row links to.
     *
     * "Before today" resolves in the user's own timezone and is computed in PHP rather
     * than SQL on purpose: the local Test Tools override is Carbon::setTestNow(), which
     * MySQL's CURDATE() cannot see.
     *
     * @return array{rows: Collection, more: int}
     */
    public function pastDueSavings(User $user): array
    {
        $today = TimezoneHelper::localNow($user->timezone)->toDateString();

        $overdue = function ($savingQuery) use ($today) {
            $savingQuery->where('status', ScheduledSaving::STATUS_PENDING)
                ->active()
                ->whereDate('saving_date', '<', $today);
        };

        $rows = $this->activePiggyBanks($user)
            ->whereHas('scheduledSavings', $overdue)
            ->withCount(['scheduledSavings as overdue_count' => $overdue])
            ->withMin(['scheduledSavings as oldest_overdue_date' => $overdue], 'saving_date')
            ->withSum(['scheduledSavings as overdue_total' => $overdue], 'amount')
            ->orderBy('oldest_overdue_date')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (PiggyBank $piggyBank) => [
                'piggy_bank_id' => $piggyBank->id,
                'piggy_bank_name' => $piggyBank->name,
                'currency' => $piggyBank->currency,
                'overdue_count' => (int) $piggyBank->overdue_count,
                'overdue_total' => (float) $piggyBank->overdue_total,
                'oldest_overdue_date' => Carbon::parse($piggyBank->oldest_overdue_date),
            ]);

        $total = $this->activePiggyBanks($user)->whereHas('scheduledSavings', $overdue)->count();

        return ['rows' => $rows, 'more' => max(0, $total - $rows->count())];
    }

    /**
     * Classic piggy banks that have never held money and are past their first month, or,
     * with a savings reminder, have seen two reminder dates pass.
     *
     * Phrased as an invitation rather than a deficiency. Scheduled banks are excluded on
     * purpose: one with no money and a past-due saving already appears above, and saying
     * it twice reads as nagging.
     *
     * "First month" applies to a bank without a savings reminder. One with a switched-on
     * reminder is judged by its reminders instead (#794), as gone quiet does: it is listed
     * once two reminder dates have passed, since with no money at all both were missed.
     * Both populations are fetched whole, merged, sorted and capped, so "more" counts both.
     *
     * @return array{rows: Collection, more: int}
     */
    public function notStartedPiggyBanks(User $user): array
    {
        $now = TimezoneHelper::localNow($user->timezone);
        $cutoff = $now->copy()->subDays(self::QUIET_DAYS);
        $today = Carbon::parse($now->toDateString());

        $withoutReminder = $this->attentionPiggyBanks($user)
            ->where('type', 'classic')
            ->where('classic_reminder_enabled', false)
            ->where('created_at', '<=', $cutoff)
            ->whereDoesntHave('transactions')
            ->get();

        $withReminder = $this->attentionReminderPiggyBanks($user)
            ->filter(fn (PiggyBank $piggyBank) => $piggyBank->transactions()->doesntExist()
                && $this->hasMissedTwoReminders($piggyBank, $piggyBank->user, $this->ownerToday($piggyBank, $user, $today)));

        $all = $withoutReminder->concat($withReminder);

        $rows = $all->sortBy([['created_at', 'asc'], ['id', 'asc']])
            ->take(self::LIST_LIMIT)
            ->values()
            ->map(fn (PiggyBank $piggyBank) => [
                'piggy_bank_id' => $piggyBank->id,
                'piggy_bank_name' => $piggyBank->name,
                'shared' => $piggyBank->isShared(),
            ]);

        return ['rows' => $rows, 'more' => max(0, $all->count() - $rows->count())];
    }

    /**
     * Scheduled piggy banks whose first saving has not come due yet.
     *
     * Informational, not a warning: a bank waiting for a date is not neglected.
     *
     * The "no money yet" test keys on a scheduled_add transaction rather than on any
     * transaction at all. A scheduled bank created with a starting amount gets a
     * starting_amount row on day one, so testing for "no transactions" would hide this
     * card from precisely the user who funded a goal and is waiting for it to begin.
     *
     * @return array{rows: Collection, more: int}
     */
    public function waitingToBeginPiggyBanks(User $user): array
    {
        $today = TimezoneHelper::localNow($user->timezone)->toDateString();

        $notYetDue = function ($savingQuery) use ($today) {
            $savingQuery->where('status', ScheduledSaving::STATUS_PENDING)
                ->active()
                ->whereDate('saving_date', '>=', $today);
        };

        // A bank qualifies only if it has an upcoming saving AND nothing overdue, so the
        // date bound sits inside the existence check rather than being filtered afterwards.
        $base = fn () => $this->activePiggyBanks($user)
            ->where('type', 'scheduled')
            ->whereDoesntHave('transactions', function ($transactionQuery) {
                $transactionQuery->where('type', 'scheduled_add');
            })
            ->whereHas('scheduledSavings', $notYetDue)
            ->whereDoesntHave('scheduledSavings', function ($savingQuery) use ($today) {
                $savingQuery->where('status', ScheduledSaving::STATUS_PENDING)
                    ->active()
                    ->whereDate('saving_date', '<', $today);
            });

        $rows = $base()
            ->withMin(['scheduledSavings as first_saving_date' => $notYetDue], 'saving_date')
            ->orderBy('first_saving_date')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (PiggyBank $piggyBank) => [
                'piggy_bank_id' => $piggyBank->id,
                'piggy_bank_name' => $piggyBank->name,
                'first_saving_date' => Carbon::parse($piggyBank->first_saving_date),
            ]);

        return ['rows' => $rows, 'more' => max(0, $base()->count() - $rows->count())];
    }

    /**
     * The user's active piggy banks, the starting point for every list on this page except
     * the two attention lists below.
     */
    private function activePiggyBanks(User $user): Builder
    {
        return PiggyBank::query()
            ->where('user_id', $user->id)
            ->where('status', 'active');
    }

    /**
     * Active piggy banks the user owns or has joined (#576): Gone quiet and Not started list
     * a shared piggy bank for its owner and every member, judged on money anyone put in.
     */
    private function attentionPiggyBanks(User $user): Builder
    {
        return PiggyBank::query()
            ->ownedOrJoinedBy($user)
            ->where('status', 'active');
    }

    /**
     * attentionPiggyBanks() with a switched-on classic reminder. The reminder is the owner's
     * rule, so each piggy bank keeps its owner as its user and is judged in the owner's
     * timezone, for a member too.
     *
     * @return Collection<int, PiggyBank>
     */
    private function attentionReminderPiggyBanks(User $user): Collection
    {
        return $this->attentionPiggyBanks($user)
            ->where('type', 'classic')
            ->where('classic_reminder_enabled', true)
            ->with('user')
            ->get();
    }

    /**
     * The owner's today: the viewer's own when they own the piggy bank, as before #576.
     */
    private function ownerToday(PiggyBank $piggyBank, User $viewer, Carbon $viewerToday): Carbon
    {
        return $piggyBank->user_id === $viewer->id
            ? $viewerToday
            : Carbon::parse(TimezoneHelper::localNow($piggyBank->user->timezone)->toDateString());
    }

    /**
     * Piggy banks that held money once and have received nothing for a month, or, with a
     * savings reminder, since their second most recent reminder date.
     *
     * Classic only in practice. The issue this implements described the card as covering
     * either type while excluding scheduled banks with nothing past due, but a scheduled
     * bank that DOES have something past due is already listed instalment by instalment
     * above, and reporting it again here contradicts the same anti-nagging rule that keeps
     * scheduled banks out of "not started". So both branches of a scheduled bank resolve
     * to "not here", and the filter says so directly rather than arriving there by
     * accident.
     *
     * A classic bank without a savings reminder has no schedule to fall behind on, so for
     * it drift has no other signal than a month without a transaction. A classic bank with
     * a switched-on reminder (#680) has told us when its owner plans to save, so it is
     * judged by its own reminders instead (#794): it is listed only when two reminder
     * dates have passed with no money in since the earlier of them, which is about two
     * weeks for a weekly rule and two months for a monthly one.
     *
     * A classic bank that has reached its target is not drifting: it has finished saving,
     * and stays active only until the user empties it (#594). So a bank whose ledger total
     * has met its target is left out of both branches. A reminder switches itself off at the
     * target, so the reminder branch's check is a guard rather than a filter that bites.
     *
     * Both populations are fetched whole, merged, sorted and then capped, so "more" counts
     * both. That is cheap because a user has at most PiggyBank::MAX_ACTIVE_PIGGY_BANKS
     * active piggy banks.
     *
     * @return array{rows: Collection, more: int}
     */
    public function goneQuietPiggyBanks(User $user): array
    {
        $now = TimezoneHelper::localNow($user->timezone);
        $cutoff = $now->copy()->subDays(self::QUIET_DAYS);
        $today = Carbon::parse($now->toDateString());

        $withoutReminder = $this->attentionPiggyBanks($user)
            ->where('type', 'classic')
            ->where('classic_reminder_enabled', false)
            ->whereHas('transactions')
            ->whereDoesntHave('transactions', function ($transactionQuery) use ($cutoff) {
                $transactionQuery->where('created_at', '>=', $cutoff);
            })
            ->where(function ($targetQuery) {
                $targetQuery->whereNull('classic_target')
                    ->orWhere('classic_target', '>', PiggyBankTransaction::query()
                        ->selectRaw('COALESCE(SUM(amount), 0)')
                        ->whereColumn('piggy_bank_transactions.piggy_bank_id', 'piggy_banks.id'));
            })
            ->withMax('transactions as last_movement_at', 'created_at')
            ->get();

        $withReminder = $this->attentionReminderPiggyBanks($user)
            ->filter(fn (PiggyBank $piggyBank) => ! $piggyBank->hasReachedTarget()
                && $this->hasMissedTwoReminders($piggyBank, $piggyBank->user, $this->ownerToday($piggyBank, $user, $today)))
            ->each(fn (PiggyBank $piggyBank) => $piggyBank->loadMax('transactions as last_movement_at', 'created_at'))
            // Held money once, as the branch without a reminder requires in SQL.
            ->filter(fn (PiggyBank $piggyBank) => $piggyBank->last_movement_at !== null);

        $all = $withoutReminder->concat($withReminder);

        $rows = $all->sortBy([['last_movement_at', 'asc'], ['id', 'asc']])
            ->take(self::LIST_LIMIT)
            ->values()
            ->map(fn (PiggyBank $piggyBank) => [
                'piggy_bank_id' => $piggyBank->id,
                'piggy_bank_name' => $piggyBank->name,
                'last_movement_at' => Carbon::parse($piggyBank->last_movement_at),
                'shared' => $piggyBank->isShared(),
            ]);

        return ['rows' => $rows, 'more' => max(0, $all->count() - $rows->count())];
    }

    /**
     * Whether a classic piggy bank's reminder has come round twice with no money in since.
     *
     * Only dates before the owner's today count: today's reminder is not missed until the
     * day is over. Three months always hold two dates of a monthly rule, and the rule's own
     * clip at classic_reminder_changed_at keeps a rule saved recently from counting dates
     * from before it existed, so a rule with fewer than two past dates is never missed.
     */
    private function hasMissedTwoReminders(PiggyBank $piggyBank, User $user, Carbon $today): bool
    {
        $pastDates = app(ClassicReminderService::class)
            ->occurrencesBetween($piggyBank, $today->copy()->subMonths(3), $today->copy()->subDay());

        if (count($pastDates) < 2) {
            return false;
        }

        return ! $this->hasMoneyInSince($piggyBank, $user, $pastDates[count($pastDates) - 2]);
    }

    /**
     * The next few savings still to come: each scheduled piggy bank's next saving, and each
     * classic piggy bank's next reminder date (#794).
     *
     * Replaces the query this dashboard used to run, which had two defects. It omitted the
     * archived filter, so a recalculation could surface a superseded instalment. It also
     * had no lower date bound at all: it sorted every pending row ascending under a limit,
     * so a user with anything overdue saw only overdue rows here and never an upcoming
     * one. Both filters are present now, and overdue savings belong to the attention
     * section instead.
     *
     * A classic piggy bank with a switched-on reminder has no saving rows, so its row is
     * built in PHP from ClassicReminderService, the function the reminder command uses. The
     * scheduled query still limits in SQL; the two lists are merged, sorted by date and cut
     * to LIST_LIMIT, and "more" counts both. A reminder day on which money has already come
     * in counts as done, so the row moves on to the next date, the way a ticked scheduled
     * saving drops off.
     *
     * @return array{rows: Collection, more: int}
     */
    public function upcomingSavings(User $user): array
    {
        $today = Carbon::parse(TimezoneHelper::localNow($user->timezone)->toDateString());

        $notYetDue = function ($savingQuery) use ($today) {
            $savingQuery->where('status', ScheduledSaving::STATUS_PENDING)
                ->active()
                ->whereDate('saving_date', '>=', $today->toDateString());
        };

        $base = fn () => $this->activePiggyBanks($user)->whereHas('scheduledSavings', $notYetDue);

        // One row per piggy bank, showing only its next saving. Listing savings let a
        // daily schedule fill every slot while other piggy banks went unmentioned.
        // The limited eager load supplies that saving's own amount without a query per row.
        $scheduledRows = $base()
            ->withMin(['scheduledSavings as next_saving_date' => $notYetDue], 'saving_date')
            ->with(['scheduledSavings' => function ($savingQuery) use ($notYetDue) {
                $notYetDue($savingQuery);
                $savingQuery->orderBy('saving_date')->limit(1);
            }])
            ->orderBy('next_saving_date')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(function (PiggyBank $piggyBank) use ($today) {
                $next = $piggyBank->scheduledSavings->first();

                return [
                    'type' => 'scheduled',
                    'piggy_bank_id' => $piggyBank->id,
                    'piggy_bank_name' => $piggyBank->name,
                    'currency' => $piggyBank->currency,
                    'amount' => $next->amount,
                    'saving_date' => $next->saving_date,
                    // Both sides are re-parsed from a bare Y-m-d so the subtraction is a
                    // whole number of calendar days, not a timezone-skewed interval.
                    'days_until' => (int) $today->diffInDays(Carbon::parse($next->saving_date->toDateString()), false),
                ];
            });

        $classicRows = $this->classicReminderPiggyBanks($user)
            ->map(fn (PiggyBank $piggyBank) => $this->nextClassicReminderRow($piggyBank, $user, $today))
            ->filter();

        $rows = $scheduledRows->concat($classicRows)
            ->sortBy([['days_until', 'asc'], ['piggy_bank_name', 'asc']])
            ->take(self::LIST_LIMIT)
            ->values();

        $total = $base()->count() + $classicRows->count();

        return ['rows' => $rows, 'more' => max(0, $total - $rows->count())];
    }

    /**
     * The user's active classic piggy banks whose savings reminder is switched on.
     *
     * The owner is set on each one, because ClassicReminderService reads the timezone
     * through the user relation and would otherwise load it once per piggy bank.
     *
     * @return Collection<int, PiggyBank>
     */
    private function classicReminderPiggyBanks(User $user): Collection
    {
        return $this->activePiggyBanks($user)
            ->where('type', 'classic')
            ->where('classic_reminder_enabled', true)
            ->get()
            ->each(fn (PiggyBank $piggyBank) => $piggyBank->setRelation('user', $user));
    }

    /**
     * The Coming up row for a classic piggy bank's next reminder, or null for an incomplete rule.
     *
     * @return array{type: string, piggy_bank_id: int, piggy_bank_name: string, currency: string, amount: float, saving_date: Carbon, days_until: int}|null
     */
    private function nextClassicReminderRow(PiggyBank $piggyBank, User $user, Carbon $today): ?array
    {
        // A rule falls at least once a month, so two months hold the next date and the one after.
        $dates = app(ClassicReminderService::class)
            ->occurrencesBetween($piggyBank, $today, $today->copy()->addMonths(2));

        $next = $dates[0] ?? null;

        if ($next === $today->toDateString() && $this->hasMoneyInSince($piggyBank, $user, $next)) {
            $next = $dates[1] ?? null;
        }

        if ($next === null) {
            return null;
        }

        return [
            'type' => 'classic',
            'piggy_bank_id' => $piggyBank->id,
            'piggy_bank_name' => $piggyBank->name,
            'currency' => $piggyBank->currency,
            'amount' => (float) $piggyBank->classic_reminder_amount,
            'saving_date' => Carbon::parse($next),
            'days_until' => (int) $today->diffInDays(Carbon::parse($next), false),
        ];
    }

    /**
     * Whether money came into the piggy bank on or after $localDate in the owner's timezone.
     *
     * created_at is stored in the application timezone, so the local midnight of $localDate
     * is converted to that timezone before comparing. Comparing dates in SQL would read the
     * stored date, which is a day off for a deposit made early in the morning far east of
     * it. Only positive rows count: a withdrawal is not money coming in.
     */
    private function hasMoneyInSince(PiggyBank $piggyBank, User $user, string $localDate): bool
    {
        $since = Carbon::parse($localDate, TimezoneHelper::normalizeOrUtc($user->timezone))
            ->startOfDay()
            ->setTimezone(config('app.timezone'));

        return $piggyBank->transactions()
            ->where('amount', '>', 0)
            ->where('created_at', '>=', $since)
            ->exists();
    }

    /**
     * Money actually present, one bucket per currency.
     *
     * One joined GROUP BY rather than a loop over models: the balance accessor on
     * PiggyBank is `transactions()->sum('amount')`, which fires a query per piggy bank.
     *
     * The join to piggy_banks is mandatory, not an optimisation. piggy_bank_transactions
     * carries no currency column, so a bare SUM would add XOF to GBP and return a
     * plausible number. The app has no exchange rates of any kind, so nothing here ever
     * crosses a currency boundary.
     *
     * All four transaction types are summed with their signs as stored, with no type
     * filter, because this measures money present rather than whether the user acted.
     * Completed and cancelled piggy banks keep their money forever, since neither
     * transition records a withdrawal, so they get their own labelled lines instead of
     * being dropped: excluding them would make this total smaller than the sum a user can
     * add up from the piggy banks list, which has no status filter of its own.
     *
     * Uncapped, unlike every list above, and deliberately so. Its length is bounded by the
     * currencies in config('currencies') rather than by anything a user can create, so
     * it cannot run away. Truncating it would hide money the user actually holds, which is
     * worse than a long card.
     *
     * @return Collection<int, array{currency: string, active: float, done: float, cancelled: float}>
     */
    public function moneyByCurrency(User $user): Collection
    {
        $totals = PiggyBankTransaction::query()
            ->join('piggy_banks', 'piggy_bank_transactions.piggy_bank_id', '=', 'piggy_banks.id')
            ->where('piggy_banks.user_id', $user->id)
            // A shared piggy bank is left out (#576): one person's share of it can fall below zero
            ->whereNull('piggy_banks.shared_at')
            ->groupBy('piggy_banks.currency', 'piggy_banks.status')
            ->selectRaw('piggy_banks.currency as currency, piggy_banks.status as status, SUM(piggy_bank_transactions.amount) as total')
            ->get();

        return $totals->groupBy('currency')
            ->map(fn (Collection $group, string $currency) => [
                'currency' => $currency,
                'active' => (float) $group->whereIn('status', ['active', 'paused'])->sum('total'),
                'done' => (float) $group->where('status', 'done')->sum('total'),
                'cancelled' => (float) $group->where('status', 'cancelled')->sum('total'),
            ])
            ->sortBy([['active', 'desc'], ['currency', 'asc']])
            ->values();
    }

    /**
     * Saving goals still in progress, one bucket per currency.
     *
     * Replaces the two methods that used to feed this card, calculateLeftToSave and
     * calculateProgressPercentages, which computed their figures over DIFFERENT
     * populations: the first skipped piggy banks whose remaining amount had reached zero
     * or gone negative, the second counted every active non-classic bank. That was
     * invisible while the card showed only the amount left and a bare percentage. The card
     * now leads with the goal and names all three figures, so they have to describe the
     * same set of piggy banks or they visibly fail to add up.
     *
     * "Left" is derived here as goal minus saved, for the same reason: three numbers
     * presented as parts of one whole must come from the same two inputs, so the card
     * cannot contradict itself. Since #470 PiggyBank::remaining_amount is derived the same
     * way (current_goal minus balance) and the cached column it used to read is no longer
     * read or written anywhere.
     *
     * A bank is in progress only while goal minus saved is positive. One that has met or
     * passed its goal without being marked done drops out of every figure together, rather
     * than out of one of them.
     *
     * Still one SUM query per piggy bank, through the balance accessor. That N+1 is the
     * subject of #482 and is deliberately left alone here: changing the query would change
     * the figures this card is meant to keep reporting unchanged.
     *
     * @return Collection<int, array{currency: string, goal: float, saved: float, left: float, count: int, percent: int}>
     */
    public function savingGoalsByCurrency(User $user): Collection
    {
        // Scheduled banks, and classic banks with a target (#594). The $left check below keeps
        // a classic bank that has reached its target off the card, as it does a scheduled one.
        $piggyBanks = PiggyBank::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            // A shared piggy bank's goal is a household goal, not this user's (#576)
            ->notShared()
            ->where(function ($typeQuery) {
                $typeQuery->where('type', '!=', 'classic')
                    ->orWhereNotNull('classic_target');
            })
            ->get();

        $buckets = [];

        foreach ($piggyBanks as $piggyBank) {
            $goal = $piggyBank->current_goal;
            $saved = (float) $piggyBank->balance;
            $left = $goal - $saved;

            if ($left <= 0) {
                continue;
            }

            $currency = $piggyBank->currency;
            $buckets[$currency]['goal'] = ($buckets[$currency]['goal'] ?? 0) + $goal;
            $buckets[$currency]['saved'] = ($buckets[$currency]['saved'] ?? 0) + $saved;
            $buckets[$currency]['left'] = ($buckets[$currency]['left'] ?? 0) + $left;
            $buckets[$currency]['count'] = ($buckets[$currency]['count'] ?? 0) + 1;
        }

        return collect($buckets)
            ->map(fn (array $bucket, string $currency) => [
                'currency' => $currency,
                'goal' => $bucket['goal'],
                'saved' => $bucket['saved'],
                'left' => $bucket['left'],
                'count' => $bucket['count'],
                // Whole numbers: a tenth of a percent is below the resolution anyone reads
                // off a progress bar.
                //
                // Capped at 99, not 100. Every piggy bank in this collection still has
                // money left to save, by the $left > 0 filter above, so 100 could only ever
                // appear through rounding: 99.6 percent of a 10,000 goal would have read
                // "100% saved" beside "40.00 left". The cap cannot understate a finished
                // goal here, because a finished goal is not in this collection at all.
                //
                // The lower bound is 0 because a balance can be driven negative by
                // unticking a saving after a manual withdrawal, which is #468.
                'percent' => $bucket['goal'] > 0
                    ? (int) max(0, min(99, round($bucket['saved'] / $bucket['goal'] * 100)))
                    : 0,
            ])
            ->sortByDesc('goal')
            ->values();
    }
}

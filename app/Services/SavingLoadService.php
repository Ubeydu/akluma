<?php

namespace App\Services;

use App\Helpers\TimezoneHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The saving load (#722): what a user's active plans already ask of them this month, per
 * week and over the next 12 months, one set of figures per currency and never combined.
 *
 * It is a plain sum of payments the app has already scheduled, plus the dates a switched-on
 * classic reminder falls on (#680); nothing is averaged or forecast. The Statistics section,
 * its guest example and the step-3 line all read it, so they always agree.
 *
 * Dates are local calendar dates and the window is built in PHP from the user's local
 * today, so Carbon::setTestNow() moves it. Amounts are summed as integer cents, as
 * StatisticsService does.
 */
class SavingLoadService
{
    /**
     * Weeks in an average month: a 365.25-day year, seven days a week, twelve months.
     */
    public const WEEKS_PER_MONTH = 365.25 / 7 / 12;

    public function __construct(private ClassicReminderService $classicReminders) {}

    /**
     * The saving load of one user's active piggy banks, one row per currency in code order.
     *
     * Counts the pending and saved, unarchived payments of active scheduled piggy banks, and
     * the reminder dates of active classic piggy banks whose reminder is switched on, capped
     * at what is left to the target when one is set. Paused, done and cancelled piggy banks
     * never count, even with pending payments left behind.
     *
     * @return Collection<int, array{currency: string, this_month: float, per_week: float, next_12_months: float, yearly_plans: array<int, array{name: string, amount: float, date: Carbon}>}>
     */
    public function forUser(User $user): Collection
    {
        $today = TimezoneHelper::localNow($user->timezone);
        [$from, $to] = $this->window($today);

        return $this->fromPayments(
            $this->scheduledPayments($user, $from, $to)->concat($this->classicPayments($user, $from, $to)),
            $today,
        );
    }

    /**
     * The guest page's example: a few USD plans placed relative to today, one of them yearly,
     * summed by the same code as a real user's plans.
     *
     * @return Collection<int, array{currency: string, this_month: float, per_week: float, next_12_months: float, yearly_plans: array<int, array{name: string, amount: float, date: Carbon}>}>
     */
    public function example(): Collection
    {
        $today = TimezoneHelper::localNow(null);
        $monthStart = $today->copy()->startOfMonth();
        $payments = collect();

        foreach (range(0, 11) as $month) {
            $payments->push($this->payment('USD', $monthStart->copy()->addMonths($month)->addDays(4), 25000, false, ''));
        }

        for ($date = $monthStart->copy()->addDays(1); $date->lt($monthStart->copy()->addMonths(12)); $date->addWeek()) {
            $payments->push($this->payment('USD', $date->copy(), 4000, false, ''));
        }

        $payments->push($this->payment('USD', $monthStart->copy()->addMonths(7)->addDays(14), 50000, true, __('saving_load.example.yearly_name')));

        return $this->fromPayments($payments, $today);
    }

    /**
     * Sums payments into the three figures per currency. "This month" is the current
     * calendar month and leaves yearly plans out; "next 12 months" runs from the first of
     * this month to the end of the eleventh month after it and includes them. Payments
     * outside that window are ignored.
     *
     * @param  Collection<int, array{currency: string, date: string, cents: int, yearly: bool, name: string}>  $payments
     * @return Collection<int, array{currency: string, this_month: float, per_week: float, next_12_months: float, yearly_plans: array<int, array{name: string, amount: float, date: Carbon}>}>
     */
    public function fromPayments(Collection $payments, Carbon $today): Collection
    {
        [$from, $to] = $this->window($today);
        $first = $from->toDateString();
        $last = $to->toDateString();
        $monthEnd = $today->copy()->endOfMonth()->toDateString();

        return $payments
            ->filter(fn (array $payment) => $payment['date'] >= $first && $payment['date'] <= $last)
            ->groupBy('currency')
            ->sortKeys()
            ->map(function (Collection $rows, string $currency) use ($monthEnd) {
                $thisMonth = $rows->where('yearly', false)->filter(fn (array $payment) => $payment['date'] <= $monthEnd)->sum('cents');

                return [
                    'currency' => $currency,
                    'this_month' => $thisMonth / 100,
                    'per_week' => round($thisMonth / self::WEEKS_PER_MONTH) / 100,
                    'next_12_months' => $rows->sum('cents') / 100,
                    'yearly_plans' => $rows->where('yearly', true)->sortBy('date')->map(fn (array $payment) => [
                        'name' => $payment['name'],
                        'amount' => $payment['cents'] / 100,
                        'date' => Carbon::parse($payment['date']),
                    ])->values()->all(),
                ];
            })
            ->values();
    }

    /**
     * @return Collection<int, array{currency: string, date: string, cents: int, yearly: bool, name: string}>
     */
    private function scheduledPayments(User $user, Carbon $from, Carbon $to): Collection
    {
        return $user->piggyBanks()
            ->where('type', 'scheduled')
            ->where('status', 'active')
            ->with(['scheduledSavings' => fn ($query) => $query->active()
                ->whereIn('status', [ScheduledSaving::STATUS_PENDING, ScheduledSaving::STATUS_SAVED])
                ->whereBetween('saving_date', [$from->toDateString(), $to->toDateString()])])
            ->get()
            ->flatMap(fn (PiggyBank $piggyBank) => $piggyBank->scheduledSavings->map(fn (ScheduledSaving $saving) => $this->payment(
                $piggyBank->currency,
                $saving->saving_date,
                $this->cents($saving->amount),
                $piggyBank->selected_frequency === 'years',
                $piggyBank->name,
            )));
    }

    /**
     * Each reminder date counts the rule's amount. With a target, dates are taken in order
     * until what is left to it runs out, so the last one may count only part of its amount.
     *
     * @return Collection<int, array{currency: string, date: string, cents: int, yearly: bool, name: string}>
     */
    private function classicPayments(User $user, Carbon $from, Carbon $to): Collection
    {
        $payments = collect();

        // A shared piggy bank's reminder is a household amount, not this user's own
        // commitment, so it is left out (#576). Scheduled piggy banks cannot be shared yet.
        $piggyBanks = $user->piggyBanks()
            ->where('type', 'classic')
            ->where('status', 'active')
            ->where('classic_reminder_enabled', true)
            ->notShared()
            ->get();

        foreach ($piggyBanks as $piggyBank) {
            $piggyBank->setRelation('user', $user);
            $left = $piggyBank->hasTarget() ? max($this->cents($piggyBank->remaining_amount), 0) : null;

            foreach ($this->classicReminders->occurrencesBetween($piggyBank, $from, $to) as $date) {
                $cents = $this->cents($piggyBank->classic_reminder_amount);

                if ($left !== null) {
                    $cents = min($cents, $left);
                    $left -= $cents;
                }

                if ($cents > 0) {
                    $payments->push($this->payment($piggyBank->currency, $date, $cents, false, $piggyBank->name));
                }
            }
        }

        return $payments;
    }

    /**
     * The first day of this month and the last day of the eleventh month after it.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function window(Carbon $today): array
    {
        $from = $today->copy()->startOfMonth();

        return [$from, $from->copy()->addMonths(11)->endOfMonth()];
    }

    /**
     * @return array{currency: string, date: string, cents: int, yearly: bool, name: string}
     */
    private function payment(string $currency, Carbon|string $date, int $cents, bool $yearly, string $name): array
    {
        return [
            'currency' => $currency,
            'date' => $date instanceof Carbon ? $date->toDateString() : $date,
            'cents' => $cents,
            'yearly' => $yearly,
            'name' => $name,
        ];
    }

    private function cents(string|float|null $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}

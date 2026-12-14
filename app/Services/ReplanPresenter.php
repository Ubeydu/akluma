<?php

namespace App\Services;

use App\Enums\ReplanMode;
use App\Enums\ReplanOutcome;
use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use Brick\Money\Money;
use Carbon\Carbon;
use Illuminate\Support\Number;

/**
 * Turns a ReplanPlan into the lines "Change Your Plan" shows (#573): the preview, the
 * confirmation and the message after the write. Every line is formatted and translated
 * here, so the page does no money or date arithmetic and only prints what it is given.
 */
class ReplanPresenter
{
    private const SHORT_DATE = 'j M Y';

    private const LONG_DATE = 'j F Y';

    /** The most savings the opened list draws; the rest is one line */
    private const LIST_LIMIT = 1000;

    /** A list longer than this scrolls inside its own box, so it gets the hint */
    private const LIST_VISIBLE = 7;

    /** The largest count the finish line gives in days, in weeks and in months, before it moves up a unit */
    private const MOST_DAYS = 60;

    private const MOST_WEEKS = 12;

    private const MOST_MONTHS = 24;

    /** An average month, for turning a count of days into months */
    private const DAYS_PER_MONTH = 30.4375;

    /**
     * The line under the field, which names today's figure for the chosen mode.
     */
    public function helper(PiggyBank $piggyBank, ReplanMode $mode): string
    {
        $currency = $piggyBank->currency;

        if ($mode === ReplanMode::Goal) {
            return __('replan.helper.goal', [
                'goal' => MoneyFormatHelper::format($piggyBank->current_goal, $currency),
                'saved' => MoneyFormatHelper::format((float) $piggyBank->ledgerBalance(), $currency),
            ]);
        }

        $left = MoneyFormatHelper::format($piggyBank->remaining_amount, $currency);
        $range = $piggyBank->pendingSavingAmountRange();

        // One amount would describe an uneven plan wrongly, so the line names the range
        if ($range !== null) {
            return __('replan.helper.amount_range', [
                'low' => MoneyFormatHelper::format((float) $range[0], $currency),
                'high' => MoneyFormatHelper::format((float) $range[1], $currency),
                'left' => $left,
            ]);
        }

        $usualAmount = $piggyBank->usualSavingAmount();

        return __('replan.helper.amount', [
            'amount' => MoneyFormatHelper::format($usualAmount === null ? null : (float) $usualAmount, $currency),
            'left' => $left,
        ]);
    }

    /**
     * Everything the preview box and the confirmation show for a plan. The confirmation
     * repeats the box's sentence and its finish line, or the two sentences of a completion.
     *
     * @return array<string, mixed>
     */
    public function preview(PiggyBank $piggyBank, ReplanPlan $plan): array
    {
        $payload = [
            'fingerprint' => $plan->fingerprint(),
            'mode' => $plan->mode->value,
            'outcome' => $plan->outcome->value,
            'helper' => $this->helper($piggyBank, $plan->mode),
        ];

        if ($plan->outcome === ReplanOutcome::Completes) {
            $complete = $this->completion($plan);

            return $payload + [
                'complete' => $complete,
                'button' => __('replan.button.finish'),
                'confirm' => [
                    'title' => __('replan.confirm.title.finish'),
                    'sentence' => $complete['title'],
                    'text' => $complete['text'],
                    'button' => __('replan.confirm.yes.finish'),
                ],
            ];
        }

        $rows = collect($plan->rows);
        $sentence = $this->sentence($plan);
        $finish = $this->finish($piggyBank, $plan);

        return $payload + [
            'sentence' => $sentence,
            'info' => $this->info($plan),
            'finish' => $finish,
            'list' => [
                'show' => trans_choice('replan.list.show', $rows->count(), ['count' => $this->count($rows->count())]),
                'hide' => trans_choice('replan.list.hide', $rows->count(), ['count' => $this->count($rows->count())]),
            ],
            'notices' => array_values(array_filter([
                $plan->mode === ReplanMode::Goal && $plan->wasUneven
                    ? __('replan.uneven')
                    : null,
                $plan->overdueCount > 0
                    ? trans_choice('replan.overdue', $plan->overdueCount, ['date' => $this->date($rows->first()['saving_date'])])
                    : null,
            ])),
            'unchanged' => $plan->outcome === ReplanOutcome::Unchanged ? __('This is already your plan.') : null,
            'button' => __('replan.button.update'),
            // The dialog repeats the question's answer and nothing else (Decision R10)
            'confirm' => [
                'title' => $plan->mode === ReplanMode::Amount
                    ? __('replan.confirm.title.amount', ['amount' => $this->money($plan->value)])
                    : __('replan.confirm.title.goal', ['goal' => $this->money($plan->newGoal)]),
                'sentence' => $sentence,
                'finish' => $finish,
                'button' => __('replan.confirm.yes.update'),
            ],
        ];
    }

    /**
     * The new savings one by one, for the list the saver opens under the preview. A plan
     * that completes the piggy bank has no new savings, so it adds nothing.
     *
     * @return array{}|array{rows: array<int, array{date: string, amount: string}>, rows_more: ?string, rows_hint: ?string}
     */
    public function schedule(ReplanPlan $plan): array
    {
        if ($plan->outcome === ReplanOutcome::Completes) {
            return [];
        }

        $rows = collect($plan->rows);
        $count = $rows->count();

        return [
            'rows' => $rows->take(self::LIST_LIMIT)->map(fn (array $row) => [
                'date' => $this->date($row['saving_date']),
                'amount' => $this->rowAmount($plan, $row),
            ])->values()->all(),
            'rows_more' => $count > self::LIST_LIMIT
                ? __('replan.list.more', [
                    'count' => $this->count($count - self::LIST_LIMIT),
                    'date' => $this->date($rows->last()['saving_date']),
                ])
                : null,
            // Above the limit the box holds only the first rows, so the hint counts those (#1139)
            'rows_hint' => match (true) {
                $count > self::LIST_LIMIT => __('replan.list.hint_first', ['count' => $this->count(self::LIST_LIMIT)]),
                $count > self::LIST_VISIBLE => __('replan.list.hint', ['count' => $this->count($count)]),
                default => null,
            },
        ];
    }

    /**
     * The message at the top of the page after a write, flashed to the session as replan_result.
     *
     * @param  PiggyBank  $piggyBank  As it is after the write, so the next saving comes from the database
     * @return array{heading: string, chips: array<int, string>, text: ?string, link: ?string}
     */
    public function result(PiggyBank $piggyBank, ReplanPlan $plan): array
    {
        if ($plan->outcome === ReplanOutcome::Completes) {
            return ['heading' => __('replan.result.finished'), 'chips' => [], 'text' => null, 'link' => null];
        }

        $currency = $piggyBank->currency;
        $next = $piggyBank->nextSaving();
        $last = collect($plan->rows)->last();

        $nextSaving = [
            'amount' => MoneyFormatHelper::format((float) $next?->amount, $currency),
            'date' => $next?->saving_date->translatedFormat(self::LONG_DATE),
        ];

        return [
            'heading' => $plan->mode === ReplanMode::Amount
                ? __('replan.result.amount', ['amount' => $this->money($plan->value)])
                : __('replan.result.goal', ['goal' => $this->money($plan->newGoal)]),
            'chips' => array_values(array_filter([
                trans_choice('replan.result.savings_left', count($plan->rows)),
                $plan->split->isEven() ? null : __('replan.result.last', [
                    'amount' => $this->money($plan->split->lastAmount),
                    'date' => $this->date($last['saving_date']),
                ]),
            ])),
            'text' => $plan->mode === ReplanMode::Amount
                ? __('replan.result.next_goal_stays', $nextSaving + ['goal' => $this->money($plan->newGoal)])
                : __('replan.result.next', $nextSaving),
            'link' => __('replan.result.link'),
        ];
    }

    /**
     * The bold sentence: how many savings the new plan has and how much each is. A last
     * saving that differs is named with its own amount, because the others are not that much.
     */
    private function sentence(ReplanPlan $plan): string
    {
        $split = $plan->split;
        $count = count($plan->rows);

        // With one saving the split's regular amount is the typed one, which no saving has
        if ($count === 1 || $split->isEven()) {
            return trans_choice('replan.sentence.even', $count, [
                'count' => $this->count($count),
                'amount' => $this->money($count === 1 ? $split->lastAmount : $split->regularAmount),
            ]);
        }

        return __('replan.sentence.uneven', [
            'count' => $this->count($count),
            'regular' => $this->count($split->regularCount),
            'amount' => $this->money($split->regularAmount),
            'last' => $this->money($split->lastAmount),
        ]);
    }

    /**
     * Why the last saving differs from the others, for the info icon beside the sentence.
     * Null when it does not differ, and for a plan of one saving.
     */
    private function info(ReplanPlan $plan): ?string
    {
        $split = $plan->split;

        if (count($plan->rows) === 1 || $split->isEven()) {
            return null;
        }

        if ($split->lastAmount->isLessThan($split->regularAmount)) {
            return trans_choice('replan.info.smaller', $split->regularCount, [
                'count' => $this->count($split->regularCount),
                'left' => $this->money($split->lastAmount),
                'amount' => $this->money($split->regularAmount),
            ]);
        }

        return __('replan.info.folded', ['left' => $this->money($split->lastAmount->minus($split->regularAmount))]);
    }

    /**
     * When the new plan finishes, and how far that is from the last date of today's plan.
     *
     * @return array{text: string, change: string}
     */
    private function finish(PiggyBank $piggyBank, ReplanPlan $plan): array
    {
        $change = match (true) {
            $plan->oldLastDate->toDateString() === $plan->newLastDate->toDateString() => __('replan.finish.same'),
            $plan->newLastDate->lessThan($plan->oldLastDate) => __('replan.finish.sooner', ['duration' => $this->duration($piggyBank, $plan)]),
            default => __('replan.finish.later', ['duration' => $this->duration($piggyBank, $plan)]),
        };

        return [
            'text' => __('replan.finish.on', ['date' => $this->date($plan->newLastDate)]),
            'change' => $change,
        ];
    }

    /**
     * The "already reached" box of a plan that completes the piggy bank: what is saved
     * against the typed goal, then what finishing does.
     *
     * @return array{title: string, text: string}
     */
    private function completion(ReplanPlan $plan): array
    {
        $amounts = ['saved' => $this->money($plan->balance), 'goal' => $this->money($plan->newGoal)];

        return [
            'title' => $plan->balance->isEqualTo($plan->newGoal)
                ? __('replan.complete.title_exact', $amounts)
                : __('replan.complete.title', $amounts),
            'text' => $plan->pendingCount > 0
                ? trans_choice('replan.complete.text', $plan->pendingCount, $amounts + ['count' => $this->count($plan->pendingCount)])
                : __('replan.complete.text_none', $amounts),
        ];
    }

    /**
     * How far the last saving moves. A small count stays in the plan's own period, and a
     * two-week plan counts weeks, because "2 periods" names nothing a saver uses. A large
     * count moves up a unit (#1139): days above 60 and weeks above 12 become months, and
     * months above 24 become years, since nobody thinks in 1,140 days. A figure that moved
     * up is rounded, so it says "about", except a monthly plan's whole years.
     */
    private function duration(PiggyBank $piggyBank, ReplanPlan $plan): string
    {
        [$from, $to] = $plan->newLastDate->lessThan($plan->oldLastDate)
            ? [$plan->newLastDate, $plan->oldLastDate]
            : [$plan->oldLastDate, $plan->newLastDate];

        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay());
        $weeks = intdiv($days, 7);
        $calendarMonths = ($to->year - $from->year) * 12 + $to->month - $from->month;
        $monthsFromDays = (int) round($days / self::DAYS_PER_MONTH);

        [$unit, $count, $rounded] = match ($piggyBank->selected_frequency) {
            'days' => $days <= self::MOST_DAYS ? ['days', $days, false] : ['months', $monthsFromDays, true],
            'weeks', 'two_weeks' => $weeks <= self::MOST_WEEKS ? ['weeks', $weeks, false] : ['months', $monthsFromDays, true],
            'years' => ['years', $to->year - $from->year, false],
            default => ['months', $calendarMonths, false],
        };

        if ($unit === 'months' && $count > self::MOST_MONTHS) {
            $rounded = $rounded || $count % 12 !== 0;
            $count = (int) round($count / 12);
            $unit = 'years';
        }

        $duration = trans_choice("replan.duration.$unit", $count, ['count' => $this->count($count)]);

        return $rounded ? __('replan.duration.about', ['duration' => $duration]) : $duration;
    }

    /**
     * @param  array{saving_number: int, amount: string, saving_date: string, skip_reminder: bool}  $row
     */
    private function rowAmount(ReplanPlan $plan, array $row): string
    {
        return MoneyFormatHelper::format((float) $row['amount'], $plan->newGoal->getCurrency()->getCurrencyCode());
    }

    /**
     * A count as the page's language writes it: "1,350" in English.
     */
    private function count(int $count): string
    {
        return (string) Number::format($count, locale: app()->getLocale());
    }

    private function money(Money $money): string
    {
        return MoneyFormatHelper::format($money->getAmount()->toFloat(), $money->getCurrency()->getCurrencyCode());
    }

    private function date(Carbon|string $date): string
    {
        return Carbon::parse($date)->translatedFormat(self::SHORT_DATE);
    }
}

<?php

namespace App\Services;

use App\Helpers\ScheduleDateHelper;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Brick\Money\Exception\MoneyMismatchException;
use Brick\Money\Money;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class PickDateCalculationService
{
    private const PERIODS = ['day', 'week', 'two_weeks', 'month', 'year'];

    /**
     * One frequency card: the saving amount for $count savings, and how many of them reach
     * the target at that amount.
     *
     * The amount is the target divided by the count, rounded up in whole units to a tidy
     * figure, at least 1 (#643, which also decides #764, refined by #12): 0.82 becomes 1,
     * 52.17 becomes 53, 473.28 becomes 475, 2,066.67 becomes 2,070, 3,846,154 becomes
     * 3,850,000, unless two significant digits leave less extra. The rule reads no raw amounts, so it
     * gives the same cards in every currency. Since the amount is never below target / count,
     * the recount never exceeds the count, and the plan can only end early when the amount
     * was lifted to a whole unit.
     *
     * @param  int  $count  Savings that fit between the first saving and the target date
     * @param  string  $period  Type of period (day, week, two_weeks, month, year)
     * @param  Money  $targetAmount  Total amount needed to save
     * @return array Calculation results with amounts and frequency
     */
    private function calculateFrequencyOption(int $count, string $period, Money $targetAmount): array
    {
        // No saving fits before the target date, so this period has no plan. The front end
        // renders nothing for it, so there is no message to translate (#908).
        if ($count <= 0) {
            return [
                'amount' => null,
                'frequency' => 0,
                'message' => null,
            ];
        }

        if (! in_array($period, self::PERIODS, true)) {
            throw new InvalidArgumentException('Invalid period type provided');
        }

        try {
            if ($count === 1) {
                // A single payment, which the front end hides: there is no plan to choose.
                $roundedAmount = $targetAmount;
                $neededPeriods = 1;
            } else {
                $roundedAmount = Money::of($this->roundedSavingAmount($targetAmount->getAmount(), $count), $targetAmount->getCurrency());
                $neededPeriods = $targetAmount->getAmount()
                    ->dividedBy($roundedAmount->getAmount(), 0, RoundingMode::Up)
                    ->toInt();
            }

            // Calculate final totals using Money arithmetic
            $totalSavings = $roundedAmount->multipliedBy($neededPeriods);

            $extraSavings = $totalSavings->minus($targetAmount);

            return [
                'amount' => [
                    'amount' => $roundedAmount,
                    'formatted_value' => $roundedAmount->formatToLocale(App::getLocale()),
                ],
                'frequency' => $neededPeriods,
                'message' => null,
                'extra_savings' => [
                    'amount' => $extraSavings,
                    'formatted_value' => $extraSavings->formatToLocale(App::getLocale()),
                ],
                'total_savings' => [
                    'amount' => $totalSavings,
                    'formatted_value' => $totalSavings->formatToLocale(App::getLocale()),
                ],
                'target_amount' => [
                    'amount' => $targetAmount,
                    'formatted_value' => $targetAmount->formatToLocale(App::getLocale()),
                ],
            ];

        } catch (Exception $e) {
            Log::error('Error in calculateFrequencyOption: '.$e->getMessage());

            return [
                'amount' => null,
                'frequency' => 0,
                'message' => null,
            ];
        }
    }

    /**
     * The target divided by the count, rounded up to whole units and then to a tidy figure
     * (#12): three-digit amounts up to a multiple of 5, longer ones up to three significant
     * digits. When rounding up to two significant digits (#643's rule) leaves a smaller
     * extra, or the same, that amount wins. Whole units come first, so the result is at least 1.
     */
    private function roundedSavingAmount(BigDecimal $target, int $count): BigInteger
    {
        $wholeUnits = $target->dividedBy($count, 0, RoundingMode::Up)->toBigInteger();
        $digits = strlen((string) $wholeUnits);

        if ($digits <= 2) {
            return $wholeUnits;
        }

        $fine = $this->roundedUpTo($wholeUnits, $digits === 3 ? BigInteger::of(5) : BigInteger::ten()->power($digits - 3));
        $coarse = $this->roundedUpTo($wholeUnits, BigInteger::ten()->power($digits - 2));

        return $this->extraAt($target, $fine)->isLessThan($this->extraAt($target, $coarse)) ? $fine : $coarse;
    }

    private function roundedUpTo(BigInteger $amount, BigInteger $step): BigInteger
    {
        return $amount->dividedBy($step, RoundingMode::Up)->multipliedBy($step);
    }

    /**
     * What saving $amount until the target is reached puts aside beyond the target.
     */
    private function extraAt(BigDecimal $target, BigInteger $amount): BigDecimal
    {
        return $target->dividedBy($amount, 0, RoundingMode::Up)->multipliedBy($amount)->minus($target);
    }

    /**
     * Savings from $start through $last for a schedule without a chosen saving day, counted
     * the way SavingScheduleService::generateSchedule() places them, so the final saving can
     * never fall after the target date. Days, weeks and two weeks use the closed form, because the
     * target date has no upper bound and a daily walk over decades would loop tens of
     * thousands of times; months and years walk the real dates.
     */
    private function countFrom(Carbon $start, Carbon $last, string $periodType): int
    {
        if ($start->toDateString() > $last->toDateString()) {
            return 0;
        }

        // Calendar days between the two dates, read in UTC so a DST change cannot shorten one.
        $days = (int) Carbon::parse($start->toDateString(), 'UTC')
            ->diffInDays(Carbon::parse($last->toDateString(), 'UTC'));

        return match ($periodType) {
            'days' => $days + 1,
            'weeks' => intdiv($days, 7) + 1,
            'two_weeks' => intdiv($days, 14) + 1,
            default => ScheduleDateHelper::occurrencesThrough($start, $last, $periodType),
        };
    }

    /**
     * Calculate every frequency option for a target date.
     *
     * A weekly or monthly first saving is passed when the saver chose a saving day on step
     * 3 (#233). That option's period count is then the number of savings from the first
     * one up to and including the target date, and the rounding below runs on it
     * unchanged, so the target date never moves and the amount follows the count. Without
     * one, the count runs from $firstSaving, the saver's tomorrow, where the schedule starts.
     * The every-two-weeks option (#1092) starts on the weekly first saving too, since a
     * chosen weekday applies to both.
     *
     * @param  Carbon|null  $weeklyFirstSaving  First saving on the chosen weekday
     * @param  Carbon|null  $monthlyFirstSaving  First saving on the chosen day of the month
     * @param  int|null  $monthlyAnchorDay  The chosen day of the month, which the first saving may be clamped below
     * @param  Carbon|null  $firstSaving  First saving without a chosen day: the saver's tomorrow (#750); the server's tomorrow when null
     */
    public function calculateAllFrequencyOptions(
        Money $price,
        ?Money $startingAmount,
        string $purchaseDate,
        ?Carbon $weeklyFirstSaving = null,
        ?Carbon $monthlyFirstSaving = null,
        ?int $monthlyAnchorDay = null,
        ?Carbon $firstSaving = null
    ): array {
        try {

            $purchaseDateTime = Carbon::parse($purchaseDate);

            // Every count starts where generateSchedule() starts a schedule without a chosen
            // day, the saver's tomorrow (#750), and counts the savings on or before the target
            // date (#643). Counting periods from now instead put the last monthly or yearly
            // saving a day after a target exactly N months or years away.
            $firstSaving ??= Carbon::tomorrow();

            // Judged against the saver's tomorrow, not the server's clock (#750)
            if ($purchaseDateTime->lt($firstSaving)) {
                return [
                    'success' => false,
                    'error' => 'Purchase date cannot be in the past.',
                ];
            }

            // Validate starting amount against price
            if ($startingAmount && $startingAmount->isGreaterThan($price)) {
                return [
                    'success' => false,
                    'error' => 'Starting amount cannot be greater than the price.',
                ];
            }

            // Calculate target amount
            $targetAmount = ! $startingAmount ? $price : $price->minus($startingAmount);

            $calculations = [
                'days' => $this->calculateFrequencyOption(
                    $this->countFrom($firstSaving, $purchaseDateTime, 'days'),
                    'day',
                    $targetAmount
                ),
                'weeks' => $this->calculateFrequencyOption(
                    $weeklyFirstSaving
                        ? ScheduleDateHelper::occurrencesThrough($weeklyFirstSaving, $purchaseDateTime, 'weeks')
                        : $this->countFrom($firstSaving, $purchaseDateTime, 'weeks'),
                    'week',
                    $targetAmount
                ),
                'two_weeks' => $this->calculateFrequencyOption(
                    $weeklyFirstSaving
                        ? ScheduleDateHelper::occurrencesThrough($weeklyFirstSaving, $purchaseDateTime, 'two_weeks')
                        : $this->countFrom($firstSaving, $purchaseDateTime, 'two_weeks'),
                    'two_weeks',
                    $targetAmount
                ),
                'months' => $this->calculateFrequencyOption(
                    $monthlyFirstSaving
                        ? ScheduleDateHelper::occurrencesThrough($monthlyFirstSaving, $purchaseDateTime, 'months', $monthlyAnchorDay)
                        : $this->countFrom($firstSaving, $purchaseDateTime, 'months'),
                    'month',
                    $targetAmount
                ),
                'years' => $this->calculateFrequencyOption(
                    $this->countFrom($firstSaving, $purchaseDateTime, 'years'),
                    'year',
                    $targetAmount
                ),
            ];

            return $calculations;

        } catch (MathException|MoneyMismatchException $e) {
            Log::error('Error calculating target amount: '.$e->getMessage());

            return [
                'success' => false,
                'error' => 'There was an issue calculating the target amount. Please check currency compatibility.',
            ];
        } catch (InvalidArgumentException $e) {
            Log::error('Invalid argument provided: '.$e->getMessage());

            return [
                'success' => false,
                'error' => 'Invalid input provided. Please check your values.',
            ];
        } catch (Exception $e) {
            Log::error('Unexpected error in calculateAllFrequencyOptions: '.$e->getMessage());

            return [
                'success' => false,
                'error' => 'An unexpected error occurred. Please try again.',
            ];
        }
    }
}

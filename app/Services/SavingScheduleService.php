<?php

namespace App\Services;

use App\Helpers\ScheduleDateHelper;
use Brick\Money\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class SavingScheduleService
{
    /**
     * Generates a complete payment schedule with dates and amounts
     *
     * @param  string  $targetDate  The target date in Y-m-d format
     * @param  int  $frequency  How many payments to generate
     * @param  string  $periodType  The type of period (days, weeks, months, years)
     * @param  array  $amountDetails  Amount details from calculation service
     * @param  Carbon|null  $startDate  First saving date: the chosen saving day (#233) or the saver's tomorrow (#750); the server's tomorrow when null
     * @param  int|null  $anchorDay  The chosen day of the month, which $startDate may be clamped below
     * @param  Money|null  $lastAmount  The final saving's amount when it differs from the others (#1079); every row has $amountDetails['amount'] when null
     * @return array Array of scheduled payments with dates and amounts
     */
    public function generateSchedule(
        string $targetDate,
        int $frequency,
        string $periodType,
        array $amountDetails,
        ?Carbon $startDate = null,
        ?int $anchorDay = null,
        ?Money $lastAmount = null
    ): array {
        //        Log::debug('Starting generateSchedule with inputs', [
        //            'target_date' => $targetDate,
        //            'frequency' => $frequency,
        //            'period_type' => $periodType
        //        ]);

        // Validate period type first
        if (! in_array($periodType, ScheduleDateHelper::PERIOD_TYPES, true)) {
            throw new InvalidArgumentException("Invalid period type: $periodType");
        }

        // $targetDate stays unread: its three callers pass three incompatible things
        // (codebase-notes/schedule-date-arithmetic.md). A chosen start comes in on its own.
        $scheduleStartDate = $startDate?->copy() ?? Carbon::tomorrow();

        //        Log::debug('Schedule start date created', [
        //            'start_date' => $scheduleStartDate->toDateString(),
        //        ]);

        $schedule = [];
        $dateFormat = $this->getDateFormatPattern($periodType);

        for ($i = 0; $i < $frequency; $i++) {
            // Walked through ScheduleDateHelper rather than a cumulative addMonth(), which
            // overflows: one month after 31 January is 3 March, so a month-end schedule used
            // to skip February and then sit on the 3rd for the rest of its life.
            $currentDate = ScheduleDateHelper::occurrence($scheduleStartDate, $i, $periodType, $anchorDay);

            $schedule[] = [
                'payment_number' => $i + 1,
                'date' => $currentDate->toDateString(),
                'formatted_date' => $currentDate->locale(App::getLocale())->isoFormat($dateFormat),
                'amount' => $i === $frequency - 1 && $lastAmount ? $lastAmount : $amountDetails['amount'],
            ];
        }

        return $schedule;
    }

    /**
     * The month in letters ("Oct 12, 2026"), because a numeric date reads as a different day
     * depending on where the saver grew up (#233).
     */
    private function getDateFormatPattern(string $periodType): string
    {
        return 'll';
    }
}

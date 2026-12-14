<?php

namespace App\Enums;

/**
 * How the Statistics page groups money (#657). Stored as its string value in
 * users.statistics_period and cast by User.
 */
enum StatisticsPeriod: string
{
    /** The last twelve weeks, Monday to Sunday. */
    case Week = 'week';

    /** The twelve months of one year. */
    case Month = 'month';

    /** Every year from the first money movement to now. */
    case Year = 'year';
}

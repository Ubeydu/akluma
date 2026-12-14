<?php

namespace App\Enums;

/**
 * What a money move does with the plan of a scheduled piggy bank (#1105). Never stored: it
 * is the optional `plan` of the Add Money and Take Out request, where a missing value means
 * Keep. The goal and the finish date stay the same under every case.
 */
enum MoneyPlanChoice: string
{
    /** Leave the pending savings as they are; the forecast strip then states the surplus or the gap. */
    case Keep = 'keep';

    /** After adding extra money, lower every pending saving so the plan ends at the goal. */
    case Lower = 'lower';

    /** After taking money out, raise the savings due after today so the plan still reaches the goal. */
    case Raise = 'raise';
}

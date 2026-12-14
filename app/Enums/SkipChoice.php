<?php

namespace App\Enums;

/**
 * What a skip does with the skipped amount (#1034). Never stored as a column: it is the
 * skip request's choice and goes into the saving_skipped event's context.
 */
enum SkipChoice: string
{
    /** Add the amount to the savings due after today; the goal and the end date stay (#572). */
    case Spread = 'spread';

    /** Lower the goal by the amount; no other saving changes. */
    case LowerGoal = 'lower_goal';
}

<?php

namespace App\Enums;

/**
 * The step 1 "First saving date" choice of scheduled creation (#962). Never stored: step 2
 * turns it into the plain Y-m-d start_date the schedule reads, so a draft resumed on a
 * later day cannot move its start.
 */
enum FirstSavingChoice: string
{
    /** No start date: the schedule starts on the saver's tomorrow (#750). */
    case Tomorrow = 'tomorrow';

    /** The saver's today, resolved to a date when step 1 is submitted. */
    case Today = 'today';

    /** A date the saver picks, today or later. */
    case Other = 'other';
}

<?php

namespace App\Enums;

/**
 * What a re-plan would do (#573), decided by ScheduleRecalculationService::plan(). Never
 * stored: the preview answers with its value, and the write acts on it.
 */
enum ReplanOutcome: string
{
    /** The pending savings are replaced by new ones. */
    case Replanned = 'replanned';

    /** The new goal is at or below what is saved, so the piggy bank is finished and no saving changes. */
    case Completes = 'completes';

    /** The goal and every pending saving would stay as they are, so there is nothing to write. */
    case Unchanged = 'unchanged';
}

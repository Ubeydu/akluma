<?php

namespace App\Enums;

/**
 * Why a scheduled piggy bank's goal changed, stored in the goal_changed event's context.
 * A recalculation cannot change the goal since #1079, so it has no case.
 */
enum GoalChangeReason: string
{
    /** The saver skipped one or more savings and chose to lower the goal by their amount (#1034). */
    case SavingSkipped = 'saving_skipped';

    /** The saver typed a new goal in "Change Your Plan" (#573). */
    case UserEdit = 'user_edit';
}

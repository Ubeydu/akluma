<?php

namespace App\Exceptions;

use App\Services\ReplanPlan;
use RuntimeException;

/**
 * The plan changed between the preview the saver saw and their confirmation (#573): a
 * saving was marked or skipped, money moved, or the saver's midnight passed. Nothing is
 * written, and the fresh plan is carried along so the page can show it at once.
 */
class StalePlanException extends RuntimeException
{
    public function __construct(public readonly ReplanPlan $plan)
    {
        parent::__construct('The plan no longer matches the preview.');
    }
}

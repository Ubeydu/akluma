<?php

namespace App\Enums;

/**
 * What the saver changes in "Change Your Plan" (#573): one thing at a time, never both.
 * Never stored: it is the `mode` of the re-plan requests, validated with Rule::enum().
 */
enum ReplanMode: string
{
    /** A new amount per saving. The goal stays, and the number of savings and the last date follow. */
    case Amount = 'amount';

    /** A new goal. The plan is remade at the usual amount (PiggyBank::usualSavingAmount()). */
    case Goal = 'goal';
}

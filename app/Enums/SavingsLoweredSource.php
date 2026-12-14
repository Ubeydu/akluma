<?php

namespace App\Enums;

/**
 * Where a lowering of the pending savings was asked for (#1105). Never stored as a column:
 * it goes into the savings_lowered event's context.
 */
enum SavingsLoweredSource: string
{
    /** The "Lower my savings" option of the forecast strip. */
    case Strip = 'strip';

    /** The "Lower my savings" choice in the Add Money dialog. */
    case AddMoney = 'add_money';
}

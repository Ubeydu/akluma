<?php

namespace App\Enums;

/**
 * Who caused a piggy bank event (#472). Stored as its string value in
 * piggy_bank_events.actor_type and cast by PiggyBankEvent.
 */
enum PiggyBankEventActor: string
{
    /** The saver who owns the piggy bank. */
    case User = 'user';

    /** An admin acting on someone else's piggy bank. */
    case Admin = 'admin';

    /** The app itself, such as marking a piggy bank done when nothing is left to save. */
    case System = 'system';
}

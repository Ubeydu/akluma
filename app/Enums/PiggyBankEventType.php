<?php

namespace App\Enums;

/**
 * What happened to a piggy bank (#472). Stored as its string value in
 * piggy_bank_events.event_type and cast by PiggyBankEvent.
 */
enum PiggyBankEventType: string
{
    /** The piggy bank was created; the origin row carrying the initial goal. */
    case Created = 'piggy_bank_created';

    /** The saver paused a scheduled piggy bank. */
    case Paused = 'piggy_bank_paused';

    /** The saver resumed a paused piggy bank, possibly moving its pending savings. */
    case Resumed = 'piggy_bank_resumed';

    /** The saver cancelled the piggy bank, which also takes it out of its vault. */
    case Cancelled = 'piggy_bank_cancelled';

    /** The saver marked the piggy bank done by hand. */
    case MarkedDone = 'piggy_bank_marked_done';

    /** The saver emptied a classic piggy bank, which withdraws everything and marks it done (#594). */
    case Emptied = 'piggy_bank_emptied';

    /** The app marked the piggy bank done because nothing was left to save. */
    case Completed = 'piggy_bank_completed';

    /** The saver skipped a scheduled saving; the context's choice says whether its amount was spread or the goal lowered (#572, #1034). */
    case SavingSkipped = 'saving_skipped';

    /** The goal of a scheduled piggy bank changed; the context's reason says why (#1034, #573). */
    case GoalChanged = 'goal_changed';

    /** The saver lowered the pending savings so the plan ends at the goal; the values hold the pending total before and after (#1105). */
    case SavingsLowered = 'savings_lowered';

    /** Someone joined a shared piggy bank through an invite link (#576). */
    case MemberJoined = 'member_joined';

    /** A member left a shared piggy bank, by Leave or by deleting their account (#576). */
    case MemberLeft = 'member_left';

    /** The owner removed a member from a shared piggy bank (#576). */
    case MemberRemoved = 'member_removed';

    /** The owner left or deleted their account and the member who joined first became the owner (#576). */
    case OwnershipTransferred = 'ownership_transferred';
}

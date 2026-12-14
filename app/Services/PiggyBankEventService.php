<?php

namespace App\Services;

use App\Enums\PiggyBankEventActor;
use App\Enums\PiggyBankEventType;
use App\Helpers\TimezoneHelper;
use App\Models\PiggyBank;
use App\Models\PiggyBankDeletion;
use App\Models\PiggyBankEvent;
use App\Models\ScheduledSaving;

/**
 * Writes the piggy bank event log (#472).
 *
 * Every site that changes a piggy bank's state calls record() itself, inside the same
 * transaction as the change wherever there is one, so an event and its change land or fail
 * together. Explicit calls rather than an observer, because the writes that matter include
 * query-builder updates and foreign key cascades that fire no model events.
 */
class PiggyBankEventService
{
    /**
     * Record one event. old and new hold only the fields the event touched.
     *
     * The actor is the signed-in user, or nobody outside a request. A System event still
     * names the user whose request triggered it.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @param  array<string, mixed>|null  $context
     */
    public function record(
        PiggyBank $piggyBank,
        PiggyBankEventType $type,
        ?array $old = null,
        ?array $new = null,
        ?array $context = null,
        ?ScheduledSaving $saving = null,
        PiggyBankEventActor $actorType = PiggyBankEventActor::User,
    ): PiggyBankEvent {
        return PiggyBankEvent::create([
            'piggy_bank_id' => $piggyBank->id,
            'scheduled_saving_id' => $saving?->id,
            'event_type' => $type,
            'actor_user_id' => auth()->id(),
            'actor_type' => $actorType,
            'old_values' => $old,
            'new_values' => $new,
            'context' => $context,
        ]);
    }

    /**
     * Record a new piggy bank's origin row, carrying the goal it started with.
     *
     * price, starting_amount and final_total are written only at creation and never
     * change, so this row is the one place the original plan sits next to later events.
     */
    public function recordCreation(PiggyBank $piggyBank): PiggyBankEvent
    {
        $new = $piggyBank->isClassic()
            ? [
                'type' => 'classic',
                'currency' => $piggyBank->currency,
                'classic_target' => $piggyBank->classic_target === null ? null : (float) $piggyBank->classic_target,
                'classic_target_date' => $piggyBank->classic_target_date?->toDateString(),
                'classic_reminder_enabled' => (bool) $piggyBank->classic_reminder_enabled,
            ]
            : [
                'type' => 'scheduled',
                'currency' => $piggyBank->currency,
                'chosen_strategy' => $piggyBank->chosen_strategy,
                'selected_frequency' => $piggyBank->selected_frequency,
                'price' => (float) $piggyBank->price,
                'starting_amount' => $piggyBank->starting_amount === null ? null : (float) $piggyBank->starting_amount,
                'final_total' => (float) $piggyBank->final_total,
                'savings_count' => $piggyBank->scheduledSavings()->count(),
            ];

        return $this->record($piggyBank, PiggyBankEventType::Created, null, $new);
    }

    /**
     * Count a piggy bank the saver is about to delete (#839). Call it before the delete.
     *
     * The row carries no link to the saver or the piggy bank: the saver's local date, the
     * type, the status and the age in whole days by the saver's calendar.
     */
    public function recordDeletion(PiggyBank $piggyBank): PiggyBankDeletion
    {
        $timezone = $piggyBank->user?->timezone;
        $today = TimezoneHelper::localNow($timezone)->startOfDay();
        $createdOn = $piggyBank->created_at->copy()->setTimezone(TimezoneHelper::normalizeOrUtc($timezone))->startOfDay();

        return PiggyBankDeletion::create([
            'deleted_on' => $today->toDateString(),
            'type' => $piggyBank->type,
            'status_at_deletion' => $piggyBank->status,
            'age_days' => (int) max(0, $createdOn->diffInDays($today)),
        ]);
    }
}

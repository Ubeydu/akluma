<?php

namespace App\Models;

use Carbon\Carbon;
use Database\Factories\ClassicReminderSendFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One classic savings reminder that fell due (#680): the send log row for a piggy bank on a
 * local date. Written by app:send-saving-reminders when the reminder is due, never in
 * advance, and unique on (piggy_bank_id, due_on). The two JSON columns carry the email
 * status and attempt count that app:retry-failed-reminders reads, as on scheduled_savings.
 *
 * @property int $id
 * @property int $piggy_bank_id
 * @property Carbon $due_on
 * @property float $amount The reminder amount at the time it fell due
 * @property array{email?: array{sent?: bool, sent_at?: string|null, processing?: bool}}|null $notification_statuses
 * @property array{email?: int}|null $notification_attempts
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read PiggyBank $piggyBank
 */
class ClassicReminderSend extends Model
{
    /** @use HasFactory<ClassicReminderSendFactory> */
    use HasFactory;

    protected $fillable = [
        'piggy_bank_id',
        'due_on',
        'amount',
        'notification_statuses',
        'notification_attempts',
    ];

    protected $casts = [
        'due_on' => 'date',
        'amount' => 'decimal:2',
        'notification_statuses' => 'array',
        'notification_attempts' => 'array',
    ];

    public function piggyBank(): BelongsTo
    {
        return $this->belongsTo(PiggyBank::class);
    }
}

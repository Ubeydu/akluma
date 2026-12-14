<?php

namespace App\Models;

use App\Enums\PiggyBankEventActor;
use App\Enums\PiggyBankEventType;
use Carbon\Carbon;
use Database\Factories\PiggyBankEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One append-only record of a piggy bank state change (#472). Written explicitly at each
 * site that changes the state, never by an observer, and never updated afterwards, so the
 * table has created_at and no updated_at. old_values and new_values hold only the fields the
 * event touched. Rows cascade with their piggy bank, and through it with the account.
 *
 * @property int $id
 * @property int $piggy_bank_id
 * @property int|null $scheduled_saving_id
 * @property PiggyBankEventType $event_type
 * @property int|null $actor_user_id
 * @property PiggyBankEventActor $actor_type
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 * @property array<string, mixed>|null $context
 * @property Carbon $created_at
 * @property-read PiggyBank $piggyBank
 * @property-read ScheduledSaving|null $scheduledSaving
 * @property-read User|null $actor
 */
class PiggyBankEvent extends Model
{
    /** @use HasFactory<PiggyBankEventFactory> */
    use HasFactory;

    const UPDATED_AT = null;

    protected $fillable = [
        'piggy_bank_id',
        'scheduled_saving_id',
        'event_type',
        'actor_user_id',
        'actor_type',
        'old_values',
        'new_values',
        'context',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event_type' => PiggyBankEventType::class,
            'actor_type' => PiggyBankEventActor::class,
            'old_values' => 'array',
            'new_values' => 'array',
            'context' => 'array',
        ];
    }

    public function piggyBank(): BelongsTo
    {
        return $this->belongsTo(PiggyBank::class);
    }

    public function scheduledSaving(): BelongsTo
    {
        return $this->belongsTo(ScheduledSaving::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}

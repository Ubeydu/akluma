<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $piggy_bank_id
 * @property int $saving_number
 * @property float $amount
 * @property float|null $saved_amount
 * @property string $status
 * @property bool $archived
 * @property int $recalculation_version
 * @property Carbon $saving_date
 * @property Carbon|null $last_modified_at
 * @property bool $skip_reminder
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read PiggyBank $piggyBank
 * @property-read Collection<int, PiggyBankTransaction> $transactions
 */
class ScheduledSaving extends Model
{
    use HasFactory;

    public const STATUS_SAVED = 'saved';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'piggy_bank_id',
        'saving_number',
        'amount',
        'saved_amount',
        'status',
        'saving_date',
        'archived',
        'recalculation_version',
        'skip_reminder',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    protected $casts = [
        'saving_date' => 'date',
        'amount' => 'decimal:2',
        'saved_amount' => 'decimal:2',
        'archived' => 'boolean',
        'last_modified_at' => 'datetime',
        'skip_reminder' => 'boolean',
    ];

    public function piggyBank(): BelongsTo
    {
        return $this->belongsTo(PiggyBank::class);
    }

    /**
     * Ledger rows recorded against this instalment.
     *
     * Marking a saving writes a positive row and unmarking writes a negative one beside
     * it, so a mark/unmark/re-mark cycle leaves three rows here for one instalment.
     * Anything reading this for timing wants the most recent positive row, not a count.
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(PiggyBankTransaction::class);
    }

    /**
     * Scope to only include non-archived scheduled savings
     */
    public function scopeActive($query): void
    {
        $query->where(function ($q) {
            $q->whereNull('archived')
                ->orWhere('archived', false);
        });
    }
}

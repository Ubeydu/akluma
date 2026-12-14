<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PiggyBankTransaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'piggy_bank_id',
        'scheduled_saving_id',
        'user_id',
        'type',
        'amount',
        'note',
        'scheduled_for',
    ];

    // Optional: Add relationships if you want to navigate back
    public function piggyBank()
    {
        return $this->belongsTo(PiggyBank::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The instalment this transaction paid, when it was one.
     *
     * NULL for every classic piggy bank transaction, for starting amounts, and for
     * manual adds and withdrawals. Only 'scheduled_add' rows carry a value.
     */
    public function scheduledSaving(): BelongsTo
    {
        return $this->belongsTo(ScheduledSaving::class);
    }
}

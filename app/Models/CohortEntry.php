<?php

namespace App\Models;

use Database\Factories\CohortEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $cohort_id
 * @property string $email
 * @property string $created_at
 * @property string $updated_at
 */
class CohortEntry extends Model
{
    /** @use HasFactory<CohortEntryFactory> */
    use HasFactory;

    protected $fillable = [
        'email',
    ];

    public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }
}

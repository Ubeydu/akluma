<?php

namespace App\Models;

use Database\Factories\CohortFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property Carbon|null $start_date
 * @property Carbon $created_at
 * @property string $updated_at
 */
class Cohort extends Model
{
    /** @use HasFactory<CohortFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'start_date',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(CohortEntry::class);
    }

    /**
     * The first day of the engagement window: the explicit start date,
     * falling back to the day the cohort was created.
     */
    public function effectiveStartDate(): string
    {
        return ($this->start_date ?? $this->created_at)->toDateString();
    }
}

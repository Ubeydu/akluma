<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * One piggy bank a saver deleted (#472, #839). It has no link to the user or the piggy bank,
 * and no name or amounts, so it survives the delete's cascade and holds no personal data.
 * deleted_on is the saver's local date, never a time of day.
 *
 * @property int $id
 * @property Carbon $deleted_on
 * @property string $type scheduled or classic
 * @property string $status_at_deletion
 * @property int $age_days
 */
class PiggyBankDeletion extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'deleted_on',
        'type',
        'status_at_deletion',
        'age_days',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'deleted_on' => 'date',
            'age_days' => 'integer',
        ];
    }
}

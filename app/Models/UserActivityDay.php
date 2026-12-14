<?php

namespace App\Models;

use Database\Factories\UserActivityDayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property Carbon $date
 * @property bool $via_app
 * @property bool $via_web
 * @property int $seconds_via_app
 * @property int $seconds_via_web
 * @property string $created_at
 * @property string $updated_at
 */
class UserActivityDay extends Model
{
    /** @use HasFactory<UserActivityDayFactory> */
    use HasFactory;

    protected $fillable = [
        'date',
        'via_app',
        'via_web',
        'seconds_via_app',
        'seconds_via_web',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'via_app' => 'boolean',
            'via_web' => 'boolean',
            'seconds_via_app' => 'integer',
            'seconds_via_web' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

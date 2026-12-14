<?php

namespace App\Models;

use Database\Factories\UserIncomeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One income declaration per (user, currency, period).
 *
 * A declaration is compared only with saving amounts of the same currency and the same
 * period. It is never converted to another period and never reconciled with another row.
 *
 * @property int $id
 * @property int $user_id
 * @property string $currency
 * @property string $period One of weeks, months, years
 * @property string $amount decimal:2 cast, so it reads back as a string
 * @property string $created_at
 * @property string $updated_at
 */
class UserIncome extends Model
{
    /** @use HasFactory<UserIncomeFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'currency',
        'period',
        'amount',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

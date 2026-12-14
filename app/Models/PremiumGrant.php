<?php

namespace App\Models;

use App\Enums\PremiumGrantSource;
use Database\Factories\PremiumGrantFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One window in which a user has Premium (#984): a paid period or a gift.
 *
 * Windows overlap, they never stack: Premium holds while any active window is open.
 * Written only through PremiumGrantService. hasPremium() reads this table and never
 * the provider columns, so changing payment provider touches only the writing code.
 *
 * @property int $id
 * @property int $user_id
 * @property PremiumGrantSource $source
 * @property string|null $provider Filled on purchase rows only
 * @property string|null $provider_reference The provider's id for the paid period
 * @property string|null $provider_subscription_id
 * @property string|null $campaign Which gift, e.g. launch-2026
 * @property int|null $granted_by The admin who gave a gift by hand
 * @property string|null $note
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at Null means no end
 * @property Carbon|null $revoked_at
 * @property string|null $revoke_reason
 */
class PremiumGrant extends Model
{
    /** @use HasFactory<PremiumGrantFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'source',
        'provider',
        'provider_reference',
        'provider_subscription_id',
        'campaign',
        'granted_by',
        'note',
        'starts_at',
        'ends_at',
        'revoked_at',
        'revoke_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => PremiumGrantSource::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    /**
     * Grants open right now: started, not ended, not revoked. The time comes from PHP,
     * never SQL, so Carbon::setTestNow() and the local test-date override move it.
     *
     * @param  Builder<PremiumGrant>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $now = now();

        $query->where('starts_at', '<=', $now)
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->whereNull('revoked_at');
    }
}

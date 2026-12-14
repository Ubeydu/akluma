<?php

namespace App\Models;

use App\Enums\PremiumSubscriptionStatus;
use Database\Factories\PremiumSubscriptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One paid subscription as the provider last described it (#985), for wording only:
 * "renews on", "you cancelled on", "your payment did not go through". Written by the
 * subscription webhooks in PaddleWebhookHandler. hasPremium() never reads this table,
 * so a mistake here can misword a sentence but never change who has Premium.
 *
 * @property int $id
 * @property int $user_id
 * @property string $provider
 * @property string $provider_subscription_id
 * @property string|null $provider_customer_id Needed to open a customer portal session
 * @property PremiumSubscriptionStatus $status
 * @property Carbon|null $next_billed_at
 * @property Carbon|null $scheduled_cancel_at When a requested cancellation takes effect
 * @property Carbon|null $cancel_requested_at When the cancellation was first seen
 * @property Carbon|null $past_due_since When the status first turned past due
 * @property Carbon $last_event_at The newest provider event applied to this row
 */
class PremiumSubscription extends Model
{
    /** @use HasFactory<PremiumSubscriptionFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'provider',
        'provider_subscription_id',
        'provider_customer_id',
        'status',
        'next_billed_at',
        'scheduled_cancel_at',
        'cancel_requested_at',
        'past_due_since',
        'last_event_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PremiumSubscriptionStatus::class,
            'next_billed_at' => 'datetime',
            'scheduled_cancel_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'past_due_since' => 'datetime',
            'last_event_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

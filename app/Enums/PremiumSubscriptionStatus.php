<?php

namespace App\Enums;

/**
 * Where a paid subscription stands at the payment provider (#985). Stored as its string
 * value in premium_subscriptions.status and cast by PremiumSubscription. The values are
 * Paddle's own; Paddle's trialing is left out because Akluma sells no trials.
 *
 * This is for wording only: whether someone has Premium comes from premium_grants.
 */
enum PremiumSubscriptionStatus: string
{
    /** Renewing, or cancelled with its period still running when scheduled_cancel_at is set. */
    case Active = 'active';

    /** A renewal payment failed and the provider is retrying it. */
    case PastDue = 'past_due';

    /** Billing stopped by the seller or by payment recovery; customers cannot pause. */
    case Paused = 'paused';

    /** Ended; a canceled subscription cannot be reopened. */
    case Canceled = 'canceled';
}

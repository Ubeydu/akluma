<?php

namespace App\Enums;

/**
 * Where a signed-in user stands with Premium, for the Pricing page, Profile and the admin
 * page (#985). Worked out by PremiumStandingService from Akluma's own tables; it decides
 * wording and which buttons show, never who has Premium. Not stored anywhere.
 */
enum PremiumStanding: string
{
    /** No Premium and no running subscription. */
    case None = 'none';

    /** Free Premium that ends on a date: the launch year or a dated gift. */
    case Gift = 'gift';

    /** Free Premium with no end date. */
    case GiftNoEnd = 'gift_no_end';

    /** A paid period still running after its subscription ended. */
    case PaidUntil = 'paid_until';

    /** A subscription that renews. */
    case Renewing = 'renewing';

    /** A subscription the customer cancelled, its period still running. */
    case Cancelling = 'cancelling';

    /** A renewal payment failed and Paddle is retrying it. */
    case PastDue = 'past_due';

    /** A subscription paused by the seller or by payment recovery. */
    case Paused = 'paused';

    /**
     * Whether Buy shows. Anyone with a running subscription sees no Buy, because a second
     * subscription would charge them twice; a gift with no end never needs one.
     */
    public function canBuy(): bool
    {
        return in_array($this, [self::None, self::Gift, self::PaidUntil], true);
    }
}

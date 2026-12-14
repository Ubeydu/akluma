<?php

namespace App\Enums;

/**
 * Why someone has Premium (#984). Stored as its string value in premium_grants.source
 * and cast by PremiumGrant. No case names a payment provider: the provider lives in its
 * own column, filled on purchase rows only.
 */
enum PremiumGrantSource: string
{
    /** One paid period, written from the payment provider's webhook (#985). */
    case Purchase = 'purchase';

    /** Free Premium from the owner, by campaign: the launch free year, marketing gifts, later gift codes. */
    case Gift = 'gift';
}

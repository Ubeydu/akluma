<?php

namespace App\Helpers;

use App\Models\User;

/**
 * Who sees what about Premium (#1031). Guests and users without Premium get a way to the
 * Pricing page; users with Premium get a confirming line instead. Both only while selling is
 * on (config features.premium_enforced): while it is off, every page shows what it showed
 * before #1031. The components in resources/views/components/premium/ ask these, so no page
 * decides it on its own.
 */
class PremiumHelper
{
    /**
     * True for a guest or a user without Premium, while selling is on.
     */
    public static function offersTo(?User $user): bool
    {
        return (bool) config('features.premium_enforced') && ! $user?->hasPremium();
    }

    /**
     * True for a user with Premium, while selling is on.
     */
    public static function includes(?User $user): bool
    {
        return (bool) config('features.premium_enforced') && (bool) $user?->hasPremium();
    }

    /**
     * Premium's prices from config/features.php, formatted with the app's currency rules, per
     * currency. The Pricing page and every offer read them here, so no price is typed into copy.
     *
     * @return array<string, array{monthly: string, yearly: string}>
     */
    public static function prices(): array
    {
        return collect(config('features.prices'))->map(fn (array $price, string $currency): array => [
            'monthly' => MoneyFormatHelper::format((float) $price['monthly'], $currency),
            'yearly' => MoneyFormatHelper::format((float) $price['yearly'], $currency),
        ])->all();
    }
}

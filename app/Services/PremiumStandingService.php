<?php

namespace App\Services;

use App\Enums\PremiumGrantSource;
use App\Enums\PremiumStanding;
use App\Enums\PremiumSubscriptionStatus;
use App\Models\PremiumSubscription;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * Works out a user's PremiumStanding and the dates its sentence needs (#985), from Akluma's
 * own tables only, so building a page never calls Paddle.
 *
 * A running subscription decides first, because it is what Buy could duplicate. Without
 * one, PremiumGrantService::currentEnd() decides, which already follows every grant to the
 * one that ends last.
 */
class PremiumStandingService
{
    /**
     * Paddle refuses to change a subscription within 30 minutes of a scheduled change, so
     * Undo cancellation shows only while the cancellation is further away than this.
     */
    public const UNDO_CUTOFF_MINUTES = 30;

    public function __construct(private PremiumGrantService $grants) {}

    /**
     * can_undo is true only for a cancellation Paddle will still let the user remove, so the
     * pages never show an Undo button that would be refused.
     *
     * @return array{standing: PremiumStanding, date: ?CarbonInterface, cancelled_at: ?CarbonInterface, subscription: ?PremiumSubscription, can_undo: bool}
     */
    public function for(User $user): array
    {
        $subscription = $user->premiumSubscriptions()
            ->where('status', '!=', PremiumSubscriptionStatus::Canceled)
            ->latest('last_event_at')
            ->first();

        $cancelTakesEffect = $subscription?->scheduled_cancel_at;
        $alreadyEnded = $cancelTakesEffect !== null && $cancelTakesEffect->lte(now());

        if ($subscription !== null && ! $alreadyEnded) {
            return match (true) {
                $subscription->status === PremiumSubscriptionStatus::PastDue => $this->standing(PremiumStanding::PastDue, $subscription->past_due_since, subscription: $subscription),
                $subscription->status === PremiumSubscriptionStatus::Paused => $this->standing(PremiumStanding::Paused, subscription: $subscription),
                $cancelTakesEffect !== null => $this->standing(
                    PremiumStanding::Cancelling,
                    $cancelTakesEffect,
                    $subscription->cancel_requested_at,
                    $subscription,
                    canUndo: $cancelTakesEffect->gt(now()->addMinutes(self::UNDO_CUTOFF_MINUTES)),
                ),
                default => $this->standing(PremiumStanding::Renewing, $subscription->next_billed_at ?? $this->grants->currentEnd($user)['ends_at'] ?? null, subscription: $subscription),
            };
        }

        $current = $this->grants->currentEnd($user);

        return match (true) {
            $current === null => $this->standing(PremiumStanding::None),
            $current['ends_at'] === null => $this->standing(PremiumStanding::GiftNoEnd),
            $current['source'] === PremiumGrantSource::Gift => $this->standing(PremiumStanding::Gift, $current['ends_at']),
            default => $this->standing(PremiumStanding::PaidUntil, $current['ends_at']),
        };
    }

    /**
     * A standing date as its sentence shows it: in the user's timezone and the page language,
     * in the premium_date_format the Profile card already uses.
     */
    public static function displayDate(?CarbonInterface $date, ?User $user): string
    {
        return (string) $date
            ?->copy()
            ->setTimezone($user?->timezone ?? config('app.timezone'))
            ->locale(app()->getLocale())
            ->translatedFormat(__('premium_date_format'));
    }

    /**
     * @return array{standing: PremiumStanding, date: ?CarbonInterface, cancelled_at: ?CarbonInterface, subscription: ?PremiumSubscription, can_undo: bool}
     */
    private function standing(PremiumStanding $standing, ?CarbonInterface $date = null, ?CarbonInterface $cancelledAt = null, ?PremiumSubscription $subscription = null, bool $canUndo = false): array
    {
        return [
            'standing' => $standing,
            'date' => $date,
            'cancelled_at' => $cancelledAt,
            'subscription' => $subscription,
            'can_undo' => $canUndo,
        ];
    }
}

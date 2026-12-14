<?php

namespace App\Services;

use App\Enums\PremiumGrantSource;
use App\Mail\PremiumGiftMail;
use App\Models\PremiumGrant;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;

/**
 * The only writer of premium_grants (#984). Gifts come from the owner (the admin page,
 * app:grant-premium, later gift codes); purchases and refunds come from the payment
 * provider's webhook (#985), which passes its own name as $provider.
 *
 * Rows are appended and revoked, never re-dated: one Purchase row per paid period, and a
 * cancellation writes nothing because the current period runs out on its own.
 */
class PremiumGrantService
{
    /**
     * Give a user Premium for free, as part of a campaign such as launch-2026. A null
     * $endsAt is a gift with no end. With $notify, the user gets PremiumGiftMail in their
     * language; a mail failure is reported but never undoes the gift.
     */
    public function grantGift(
        User $user,
        CarbonInterface $startsAt,
        ?CarbonInterface $endsAt,
        string $campaign,
        ?User $grantedBy = null,
        ?string $note = null,
        bool $notify = false,
    ): PremiumGrant {
        if (trim($campaign) === '') {
            throw new InvalidArgumentException('A gift needs a campaign.');
        }

        $this->guardWindow($startsAt, $endsAt);

        $grant = $user->premiumGrants()->create([
            'source' => PremiumGrantSource::Gift,
            'campaign' => $campaign,
            'granted_by' => $grantedBy?->id,
            'note' => $note,
            'starts_at' => $this->inAppTimezone($startsAt),
            'ends_at' => $endsAt ? $this->inAppTimezone($endsAt) : null,
        ]);

        if ($notify) {
            $this->sendGiftMail($user, $grant);
        }

        return $grant;
    }

    /**
     * Record one paid period. Idempotent on ($provider, $reference): a repeated or late
     * webhook returns the existing row unchanged, and the unique index settles a race.
     */
    public function recordPurchase(
        User $user,
        string $provider,
        string $reference,
        ?string $subscriptionId,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
    ): PremiumGrant {
        $this->guardWindow($startsAt, $endsAt);

        return PremiumGrant::query()->createOrFirst(
            ['provider' => $provider, 'provider_reference' => $reference],
            [
                'user_id' => $user->id,
                'source' => PremiumGrantSource::Purchase,
                'provider_subscription_id' => $subscriptionId,
                'starts_at' => $this->inAppTimezone($startsAt),
                'ends_at' => $this->inAppTimezone($endsAt),
            ],
        );
    }

    /**
     * End a grant now. Revoking an already revoked grant changes nothing, so the first
     * reason and time stay on the row.
     */
    public function revoke(PremiumGrant $grant, string $reason): void
    {
        if ($grant->revoked_at !== null) {
            return;
        }

        $grant->forceFill([
            'revoked_at' => now(),
            'revoke_reason' => $reason,
        ])->save();
    }

    /**
     * Revoke the one paid period a refund covers. False when no row matches, because a
     * refund webhook can arrive for a payment Akluma never recorded.
     */
    public function revokePurchase(string $provider, string $reference, string $reason): bool
    {
        $grant = PremiumGrant::query()
            ->where('provider', $provider)
            ->where('provider_reference', $reference)
            ->first();

        if ($grant === null) {
            return false;
        }

        $this->revoke($grant, $reason);

        return true;
    }

    /**
     * Whether a subscription still has a paid period the customer is owed: an unrevoked
     * purchase from it that has not ended, running now or paid ahead. Gifts and other
     * subscriptions do not count, so a refund on a gifted user still ends the subscription
     * (#1020).
     */
    public function paidPeriodRemains(string $provider, string $subscriptionId): bool
    {
        return PremiumGrant::query()
            ->where('source', PremiumGrantSource::Purchase)
            ->where('provider', $provider)
            ->where('provider_subscription_id', $subscriptionId)
            ->whereNull('revoked_at')
            ->where('ends_at', '>', now())
            ->exists();
    }

    /**
     * When the user's Premium ends, following every grant that covers now or starts
     * before the coverage runs out, so a gift set to begin when the current one ends
     * extends the date. Null when the user has no Premium now; ends_at is null when a
     * grant without an end is in the chain. The source is that of the grant giving the end.
     *
     * @return array{ends_at: ?CarbonInterface, source: PremiumGrantSource}|null
     */
    public function currentEnd(User $user): ?array
    {
        $now = now();

        $grants = $user->premiumGrants()
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->orderBy('starts_at')
            ->get();

        $coveredUntil = $now;
        $last = null;

        foreach ($grants as $grant) {
            if ($grant->starts_at->gt($coveredUntil)) {
                break;
            }

            if ($grant->ends_at === null) {
                return ['ends_at' => null, 'source' => $grant->source];
            }

            if ($grant->ends_at->gt($coveredUntil)) {
                $coveredUntil = $grant->ends_at;
                $last = $grant;
            }
        }

        return $last ? ['ends_at' => $last->ends_at, 'source' => $last->source] : null;
    }

    /**
     * The email names when the user's Premium ends as a whole, which is later than the
     * gift's own end when another grant follows it.
     */
    private function sendGiftMail(User $user, PremiumGrant $grant): void
    {
        $current = $this->currentEnd($user);
        $endsAt = $current ? $current['ends_at'] : $grant->ends_at;

        rescue(fn () => Mail::to($user)
            ->locale($user->language ?? config('app.locale'))
            ->send(new PremiumGiftMail($user, $endsAt)));
    }

    /**
     * Eloquent stores a date's wall-clock time without converting it, so a webhook time
     * in another zone would be saved hours off whenever it differs from APP_TIMEZONE.
     * Moving it to the app timezone keeps the moment.
     */
    private function inAppTimezone(CarbonInterface $time): CarbonInterface
    {
        return $time->copy()->setTimezone(config('app.timezone'));
    }

    private function guardWindow(CarbonInterface $startsAt, ?CarbonInterface $endsAt): void
    {
        if ($endsAt !== null && $endsAt->lte($startsAt)) {
            throw new InvalidArgumentException('A grant must end after it starts.');
        }
    }
}

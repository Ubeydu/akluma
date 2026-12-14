<?php

namespace App\Services;

use App\Enums\PremiumGrantSource;
use App\Enums\PremiumSubscriptionStatus;
use App\Jobs\CancelRefundedPaddleSubscriptionJob;
use App\Mail\PaddleDuplicateSubscriptionAlert;
use App\Models\PremiumGrant;
use App\Models\PremiumSubscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;

/**
 * Turns Paddle notifications into Premium grants (#985). Returns true when Paddle should
 * stop sending the event (it was handled, or deliberately ignored) and false when it
 * should try again. Known problems never throw, because a thrown exception would log a
 * stack trace on each of Paddle's retries.
 *
 * Paddle's payloads hold the buyer's name, card details and address, so log lines carry
 * only the event id, the event type, Paddle ids and the Akluma user id. Never log a payload.
 */
class PaddleWebhookHandler
{
    public const PROVIDER = 'paddle';

    /**
     * How long a refund for a payment Akluma never recorded is retried. A refund that
     * arrives before its payment does so within minutes; after this, the payment was one
     * Akluma deliberately ignored, and retrying for days would never resolve it.
     */
    public const UNMATCHED_REFUND_RETRY_MINUTES = 60;

    public function __construct(
        private PremiumGrantService $grants,
        private PaddleCustomData $customData,
        private PaddleCheckoutGuard $checkoutGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $event
     */
    public function handle(array $event): bool
    {
        $type = (string) ($event['event_type'] ?? '');

        return match (true) {
            $type === 'transaction.completed' => $this->transactionCompleted($event),
            $type === 'adjustment.created', $type === 'adjustment.updated' => $this->adjustment($event),
            str_starts_with($type, 'subscription.') => $this->subscription($event),
            default => true,
        };
    }

    /**
     * Every subscription.* event carries the whole subscription, so each one updates the
     * row the same way (Paddle: subscription.updated "covers them all"). An event older
     * than the row's last_event_at is skipped, because Paddle does not guarantee order.
     *
     * @param  array<string, mixed>  $event
     */
    private function subscription(array $event): bool
    {
        $subscription = $event['data'] ?? [];
        $subscriptionId = $subscription['id'] ?? null;

        if (! is_string($subscriptionId) || ! $this->sellsPremium($subscription)) {
            $this->log('info', 'Paddle subscription event ignored: not a Premium subscription.', $event);

            return true;
        }

        $status = PremiumSubscriptionStatus::tryFrom((string) ($subscription['status'] ?? ''));

        if ($status === null) {
            $this->log('warning', 'Paddle subscription event ignored: unknown status.', $event, [
                'subscription' => $subscriptionId,
                'status' => $subscription['status'] ?? null,
            ]);

            return true;
        }

        $occurredAt = $this->time($event['occurred_at'] ?? null) ?? now();

        $row = PremiumSubscription::query()
            ->where('provider', self::PROVIDER)
            ->where('provider_subscription_id', $subscriptionId)
            ->first();

        if ($row !== null && $occurredAt->lt($row->last_event_at)) {
            $this->log('info', 'Paddle subscription event skipped: older than the last one applied.', $event, ['subscription' => $subscriptionId]);

            return true;
        }

        $user = $row?->user ?? $this->userForSubscription($subscriptionId) ?? $this->customData->userFrom($subscription['custom_data'] ?? null);

        if ($user === null) {
            $this->log('error', 'Paddle subscription with no Akluma user.', $event, ['subscription' => $subscriptionId]);

            return true;
        }

        $scheduledChange = $subscription['scheduled_change'] ?? null;
        $cancels = ($scheduledChange['action'] ?? null) === 'cancel';
        $stillPastDue = $row?->status === PremiumSubscriptionStatus::PastDue && $row->past_due_since !== null;

        PremiumSubscription::query()->updateOrCreate(
            ['provider' => self::PROVIDER, 'provider_subscription_id' => $subscriptionId],
            [
                'user_id' => $user->id,
                'provider_customer_id' => $subscription['customer_id'] ?? $row?->provider_customer_id,
                'status' => $status,
                'next_billed_at' => $this->time($subscription['next_billed_at'] ?? null),
                'scheduled_cancel_at' => $cancels ? $this->time($scheduledChange['effective_at'] ?? null) : null,
                'cancel_requested_at' => $cancels ? ($row?->cancel_requested_at ?? $occurredAt) : null,
                'past_due_since' => $status === PremiumSubscriptionStatus::PastDue
                    ? ($stillPastDue ? $row->past_due_since : $occurredAt)
                    : null,
                'last_event_at' => $occurredAt,
            ],
        );

        $this->log('info', 'Paddle subscription recorded.', $event, [
            'subscription' => $subscriptionId,
            'status' => $status->value,
            'user' => $user->id,
        ]);

        return true;
    }

    /**
     * One paid period: a Purchase grant from the billing period's start to its end.
     *
     * @param  array<string, mixed>  $event
     */
    private function transactionCompleted(array $event): bool
    {
        $transaction = $event['data'] ?? [];
        $transactionId = $transaction['id'] ?? null;
        $subscriptionId = $transaction['subscription_id'] ?? null;

        if (! is_string($transactionId) || ! is_string($subscriptionId)) {
            $this->log('info', 'Paddle transaction ignored: not a subscription payment.', $event);

            return true;
        }

        if (! $this->sellsPremium($transaction)) {
            $this->log('info', 'Paddle transaction ignored: no Premium price on it.', $event, ['transaction' => $transactionId]);

            return true;
        }

        $startsAt = $transaction['billing_period']['starts_at'] ?? null;
        $endsAt = $transaction['billing_period']['ends_at'] ?? null;

        if (! is_string($startsAt) || ! is_string($endsAt)) {
            $this->log('warning', 'Paddle transaction has no billing period; asking Paddle to retry.', $event, ['transaction' => $transactionId]);

            return false;
        }

        $knownSubscriptionUser = $this->userForSubscription($subscriptionId);

        $user = $knownSubscriptionUser ?? $this->customData->userFrom($transaction['custom_data'] ?? null);

        if ($user === null) {
            $this->log('error', 'Paddle payment with no Akluma user: refund it in the Paddle dashboard.', $event, [
                'transaction' => $transactionId,
                'subscription' => $subscriptionId,
            ]);

            return true;
        }

        if ($knownSubscriptionUser === null) {
            $this->reportDuplicateSubscription($user, $subscriptionId, $transactionId, $event);
        }

        try {
            $this->grants->recordPurchase(
                $user,
                self::PROVIDER,
                $transactionId,
                $subscriptionId,
                Carbon::parse($startsAt),
                Carbon::parse($endsAt),
            );
        } catch (InvalidArgumentException) {
            $this->log('error', 'Paddle transaction has an invalid billing period; no grant written.', $event, ['transaction' => $transactionId, 'user' => $user->id]);

            return true;
        }

        $this->checkoutGuard->paymentRecorded($user);

        $this->log('info', 'Paddle payment recorded as a Premium grant.', $event, ['transaction' => $transactionId, 'user' => $user->id]);

        return true;
    }

    /**
     * An approved full refund, or a chargeback the customer won, revokes the one period
     * that payment bought. Nothing else changes a grant. When that leaves the subscription
     * with no paid period, it is cancelled too, so Paddle never charges again (#1020).
     *
     * @param  array<string, mixed>  $event
     */
    private function adjustment(array $event): bool
    {
        $adjustment = $event['data'] ?? [];
        $action = $adjustment['action'] ?? null;
        $status = $adjustment['status'] ?? null;
        $transactionId = $adjustment['transaction_id'] ?? null;

        $revokes = match ($action) {
            'refund' => $status === 'approved' && $this->refundsWholePayment($adjustment),
            'chargeback' => ! in_array($status, ['rejected', 'reversed'], true),
            default => false,
        };

        if (! $revokes || ! is_string($transactionId)) {
            $this->log('info', 'Paddle adjustment changes no grant.', $event, [
                'action' => $action,
                'type' => $adjustment['type'] ?? null,
                'status' => $status,
            ]);

            return true;
        }

        if ($this->grants->revokePurchase(self::PROVIDER, $transactionId, $action)) {
            $this->log('info', 'Paddle '.$action.' revoked a Premium grant.', $event, ['transaction' => $transactionId]);

            $this->cancelWhenNothingIsLeft($transactionId, $adjustment['subscription_id'] ?? null, $event);

            return true;
        }

        $occurredAt = isset($event['occurred_at']) ? Carbon::parse($event['occurred_at']) : now();

        if ($occurredAt->lt(now()->subMinutes(self::UNMATCHED_REFUND_RETRY_MINUTES))) {
            $this->log('warning', 'Paddle '.$action.' for a payment Akluma never recorded; giving up.', $event, ['transaction' => $transactionId]);

            return true;
        }

        $this->log('info', 'Paddle '.$action.' arrived before its payment; asking Paddle to retry.', $event, ['transaction' => $transactionId]);

        return false;
    }

    /**
     * Queue the cancel when the refunded payment's subscription has no paid period left.
     * A refund of an older payment while a later one still runs leaves it renewing. The
     * subscription comes from the adjustment, or from the revoked grant when Paddle sends
     * none. Paddle's retries of the same event queue the job again, which then finds the
     * row cancelled and does nothing.
     *
     * @param  array<string, mixed>  $event
     */
    private function cancelWhenNothingIsLeft(string $transactionId, mixed $subscriptionId, array $event): void
    {
        $grant = PremiumGrant::query()
            ->where('provider', self::PROVIDER)
            ->where('provider_reference', $transactionId)
            ->first();

        $subscriptionId = is_string($subscriptionId) ? $subscriptionId : $grant?->provider_subscription_id;

        if ($grant === null || $subscriptionId === null || $this->grants->paidPeriodRemains(self::PROVIDER, $subscriptionId)) {
            return;
        }

        CancelRefundedPaddleSubscriptionJob::dispatch($subscriptionId, $grant->user_id);

        $this->log('info', 'Paddle subscription left with no paid period; cancelling it.', $event, [
            'subscription' => $subscriptionId,
            'user' => $grant->user_id,
        ]);
    }

    /**
     * Whether an adjustment gives back the whole payment. Paddle sends `type: full` only for
     * an adjustment of the grand total; a refund made in the dashboard picks the line item and
     * arrives as `type: partial` with that item `type: full` (seen on staging, #985). An Akluma
     * payment has exactly one item, Premium at quantity 1, so every item in full is the whole
     * payment. A refund of part of an item revokes nothing.
     *
     * @param  array<string, mixed>  $adjustment
     */
    private function refundsWholePayment(array $adjustment): bool
    {
        if (($adjustment['type'] ?? null) === 'full') {
            return true;
        }

        $items = $adjustment['items'] ?? [];

        if (! is_array($items) || $items === []) {
            return false;
        }

        foreach ($items as $item) {
            if (! is_array($item) || ($item['type'] ?? null) !== 'full') {
                return false;
            }
        }

        return true;
    }

    /**
     * The user who paid for this subscription before, found through an earlier grant.
     * Renewals are matched this way instead of through their custom data, so a change of
     * app key can never stop a running subscription from renewing Premium.
     */
    private function userForSubscription(string $subscriptionId): ?User
    {
        $userId = PremiumGrant::query()
            ->where('provider', self::PROVIDER)
            ->where('provider_subscription_id', $subscriptionId)
            ->value('user_id');

        return $userId ? User::query()->find($userId) : null;
    }

    /**
     * A provider timestamp moved to the app timezone, since Eloquent stores the wall-clock
     * time without converting it (as PremiumGrantService does for grants).
     */
    private function time(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== ''
            ? Carbon::parse($value)->setTimezone(config('app.timezone'))
            : null;
    }

    /**
     * A transaction or a subscription for one of the two Premium prices.
     *
     * @param  array<string, mixed>  $transaction
     */
    private function sellsPremium(array $transaction): bool
    {
        $premiumPrices = array_filter([
            config('services.paddle.prices.monthly'),
            config('services.paddle.prices.yearly'),
        ]);

        return collect($transaction['items'] ?? [])
            ->contains(fn ($item) => in_array($item['price']['id'] ?? null, $premiumPrices, true));
    }

    /**
     * A first payment for a new subscription while the user already holds a live paid
     * grant from another one means they pay twice. Nothing is undone automatically: the
     * admin gets an email and cancels and refunds the newer subscription in Paddle.
     *
     * @param  array<string, mixed>  $event
     */
    private function reportDuplicateSubscription(User $user, string $subscriptionId, string $transactionId, array $event): void
    {
        $otherSubscriptionId = PremiumGrant::query()
            ->active()
            ->where('user_id', $user->id)
            ->where('source', PremiumGrantSource::Purchase)
            ->where('provider', self::PROVIDER)
            ->where('provider_subscription_id', '!=', $subscriptionId)
            ->value('provider_subscription_id');

        if ($otherSubscriptionId === null) {
            return;
        }

        $this->log('error', 'Paddle duplicate subscription: the user already pays for another one.', $event, [
            'user' => $user->id,
            'subscription' => $subscriptionId,
            'other_subscription' => $otherSubscriptionId,
        ]);

        rescue(fn () => Mail::to(config('mail.admin_address'))->queue(
            new PaddleDuplicateSubscriptionAlert($user->id, $subscriptionId, $otherSubscriptionId, $transactionId),
        ));
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $context
     */
    private function log(string $level, string $message, array $event, array $context = []): void
    {
        Log::log($level, $message, [
            'event_id' => $event['event_id'] ?? null,
            'event_type' => $event['event_type'] ?? null,
            ...$context,
        ]);
    }
}

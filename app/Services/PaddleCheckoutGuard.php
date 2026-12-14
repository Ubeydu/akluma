<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * The server side of "never charge twice" at checkout (#985, layer A). Two short-lived
 * notes per user, both kept for 30 minutes:
 *
 * - The transaction made for a plan. Every Buy click for that plan gets the same one, so
 *   two tabs open one payment, and Paddle takes payment for a transaction only once.
 * - "Payment pending", set when Paddle.js reports a completed checkout and cleared when
 *   the webhook records the grant. While it is set, no new checkout starts, which covers
 *   the seconds before the webhook arrives and the Pricing page still offers Buy.
 *
 * Both expire on their own, so an abandoned checkout or a lost webhook never blocks
 * anyone for long; the admin alert in PaddleWebhookHandler catches what slips through.
 */
class PaddleCheckoutGuard
{
    public const MINUTES = 30;

    /**
     * The transaction for this user and plan, created through $create only when none is
     * remembered.
     *
     * @param  Closure(): string  $create
     */
    public function transactionFor(User $user, string $plan, Closure $create): string
    {
        return Cache::remember($this->transactionKey($user, $plan), now()->addMinutes(self::MINUTES), $create);
    }

    /**
     * Mark a payment pending, but only for a transaction this server made for the user.
     */
    public function markPending(User $user, string $transactionId): bool
    {
        $ours = collect(['monthly', 'yearly'])
            ->contains(fn (string $plan) => Cache::get($this->transactionKey($user, $plan)) === $transactionId);

        if (! $ours) {
            return false;
        }

        Cache::put($this->pendingKey($user), $transactionId, now()->addMinutes(self::MINUTES));

        return true;
    }

    public function isPending(User $user): bool
    {
        return Cache::has($this->pendingKey($user));
    }

    /**
     * The webhook has recorded the payment: the pending note and the remembered
     * transactions go, so a later purchase starts afresh.
     */
    public function paymentRecorded(User $user): void
    {
        Cache::forget($this->pendingKey($user));
        Cache::forget($this->transactionKey($user, 'monthly'));
        Cache::forget($this->transactionKey($user, 'yearly'));
    }

    private function transactionKey(User $user, string $plan): string
    {
        return "paddle:checkout:{$user->id}:{$plan}";
    }

    private function pendingKey(User $user): string
    {
        return "paddle:checkout-pending:{$user->id}";
    }
}

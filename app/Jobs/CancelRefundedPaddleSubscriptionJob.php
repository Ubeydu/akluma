<?php

namespace App\Jobs;

use App\Enums\PremiumSubscriptionStatus;
use App\Mail\PaddleCancelFailedAlert;
use App\Models\PremiumSubscription;
use App\Services\PaddleClient;
use App\Services\PaddleWebhookHandler;
use App\Services\PremiumGrantService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Cancels a subscription at Paddle once a refund or a chargeback has left it with no paid
 * period (#1020), so Paddle never charges for a period the customer was paid back for.
 * PaddleWebhookHandler dispatches it after revoking the grant; running it in the queue
 * keeps Paddle's call out of the webhook's five seconds.
 *
 * A subscription Paddle already cancelled (Paddle cancels some chargebacks itself) counts
 * as done. Any other failure is retried, and after the last try the admin gets an email to
 * cancel it by hand. The grant stays revoked whatever happens here.
 */
class CancelRefundedPaddleSubscriptionJob implements ShouldQueue
{
    use Queueable;

    public $tries = 4;

    /** @var list<int> */
    public $backoff = [60, 300, 900];

    /**
     * The error codes Paddle documents for acting on a subscription that is already
     * cancelled.
     */
    public const ALREADY_CANCELED_CODES = [
        'subscription_is_canceled_action_invalid',
        'subscription_update_when_canceled',
    ];

    public function __construct(public string $subscriptionId, public int $userId) {}

    public function handle(PaddleClient $paddle, PremiumGrantService $grants): void
    {
        if ($grants->paidPeriodRemains(PaddleWebhookHandler::PROVIDER, $this->subscriptionId)) {
            Log::info('Paddle subscription kept: a paid period from it remains.', $this->context());

            return;
        }

        $row = PremiumSubscription::query()
            ->where('provider', PaddleWebhookHandler::PROVIDER)
            ->where('provider_subscription_id', $this->subscriptionId)
            ->first();

        if ($row?->status === PremiumSubscriptionStatus::Canceled) {
            return;
        }

        try {
            $subscription = $paddle->cancelSubscription($this->subscriptionId);
        } catch (RequestException $exception) {
            if (! in_array($exception->response->json('error.code'), self::ALREADY_CANCELED_CODES, true)) {
                throw $exception;
            }

            $row?->forceFill($this->ended(null))->save();

            Log::info('Paddle subscription was already cancelled.', $this->context());

            return;
        }

        $row?->forceFill($this->ended($subscription))->save();

        Log::info('Paddle subscription cancelled after a refund.', $this->context());
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Paddle subscription could not be cancelled after a refund: cancel it in the Paddle dashboard.', [
            ...$this->context(),
            'error' => $exception ? class_basename($exception) : null,
        ]);

        rescue(fn () => Mail::to(config('mail.admin_address'))->queue(
            new PaddleCancelFailedAlert($this->userId, $this->subscriptionId),
        ));
    }

    /**
     * The row as Paddle's answer leaves it. last_event_at stays, so the subscription.canceled
     * webhook that follows is never skipped as older (as Undo does).
     *
     * @param  array<string, mixed>|null  $subscription
     * @return array<string, mixed>
     */
    private function ended(?array $subscription): array
    {
        $nextBilledAt = $subscription['next_billed_at'] ?? null;

        return [
            'status' => PremiumSubscriptionStatus::tryFrom((string) ($subscription['status'] ?? '')) ?? PremiumSubscriptionStatus::Canceled,
            'next_billed_at' => is_string($nextBilledAt) ? Carbon::parse($nextBilledAt)->setTimezone(config('app.timezone')) : null,
            'scheduled_cancel_at' => null,
            'cancel_requested_at' => null,
            'past_due_since' => null,
        ];
    }

    /**
     * @return array{subscription: string, user: int}
     */
    private function context(): array
    {
        return ['subscription' => $this->subscriptionId, 'user' => $this->userId];
    }
}

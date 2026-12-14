<?php

namespace App\Services;

use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * The only code that calls Paddle's API (#985). It makes five calls and nothing else:
 * Paddle's webhook IP addresses for the allowlist, a transaction for each Buy click, a
 * customer portal session when a subscriber presses a billing button, removing a
 * scheduled cancellation for Undo, and cancelling a refunded subscription (#1020).
 * Nothing here runs while a page is built, and entitlement never depends on it.
 *
 * Every failure, a connection error or a 4xx or 5xx answer, throws HttpClientException,
 * so callers catch one type. The class logs nothing, so no Paddle response reaches a log.
 */
class PaddleClient
{
    /**
     * Paddle's IPv4 ranges for the environment the client is configured for.
     *
     * @return list<string>
     *
     * @throws HttpClientException
     */
    public function ipAddresses(): array
    {
        return $this->request()->get('/ips')->throw()->json('data.ipv4_cidrs', []);
    }

    /**
     * A transaction for one Premium price, carrying Akluma's signed custom data, for the
     * checkout to collect. Paddle takes payment for a transaction only once, so handing
     * the same one to a second tab cannot charge twice.
     *
     * @param  array<string, mixed>  $customData
     *
     * @throws HttpClientException
     */
    public function createTransaction(string $priceId, array $customData): string
    {
        return $this->request()
            ->post('/transactions', [
                'items' => [['price_id' => $priceId, 'quantity' => 1]],
                'custom_data' => $customData,
            ])
            ->throw()
            ->json('data.id');
    }

    /**
     * A portal session for one subscription. The links sign the customer in and expire,
     * so they are created when the button is pressed and never stored.
     *
     * @return array{overview: string, cancel: ?string, update_payment_method: ?string}
     *
     * @throws HttpClientException
     */
    public function createPortalSession(string $customerId, string $subscriptionId): array
    {
        $urls = $this->request()
            ->post("/customers/{$customerId}/portal-sessions", ['subscription_ids' => [$subscriptionId]])
            ->throw()
            ->json('data.urls');

        $subscription = collect($urls['subscriptions'] ?? [])->firstWhere('id', $subscriptionId);

        return [
            'overview' => $urls['general']['overview'],
            'cancel' => $subscription['cancel_subscription'] ?? null,
            'update_payment_method' => $subscription['update_subscription_payment_method'] ?? null,
        ];
    }

    /**
     * Remove a scheduled cancellation, so the subscription renews on its original date.
     * Paddle accepts only null for scheduled_change.
     *
     * @return array<string, mixed> the subscription as Paddle returns it
     *
     * @throws HttpClientException
     */
    public function removeScheduledChange(string $subscriptionId): array
    {
        return $this->request()
            ->patch("/subscriptions/{$subscriptionId}", ['scheduled_change' => null])
            ->throw()
            ->json('data');
    }

    /**
     * Cancel a subscription now, so Paddle bills it no more (#1020). A cancelled
     * subscription cannot be reopened.
     *
     * @return array<string, mixed> the subscription as Paddle returns it
     *
     * @throws HttpClientException
     */
    public function cancelSubscription(string $subscriptionId): array
    {
        return $this->request()
            ->post("/subscriptions/{$subscriptionId}/cancel", ['effective_from' => 'immediately'])
            ->throw()
            ->json('data');
    }

    private function request(): PendingRequest
    {
        $baseUrl = config('services.paddle.sandbox')
            ? 'https://sandbox-api.paddle.com'
            : 'https://api.paddle.com';

        return Http::baseUrl($baseUrl)
            ->withToken((string) config('services.paddle.api_key'))
            ->acceptJson()
            ->timeout(5);
    }
}

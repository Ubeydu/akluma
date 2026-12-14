<?php

use App\Services\PaddleClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * PaddleClient (#985), the only code that calls Paddle's API. Every call is faked; the
 * tests check what is sent, where it goes and what comes back.
 */

beforeEach(function () {
    config([
        'services.paddle.sandbox' => true,
        'services.paddle.api_key' => 'test-api-key',
    ]);
    $this->client = app(PaddleClient::class);
});

it('calls the sandbox API with the bearer key and returns the IP ranges', function () {
    Http::fake([
        'sandbox-api.paddle.com/ips' => Http::response(['data' => ['ipv4_cidrs' => ['34.194.127.46/32', '54.234.237.108/32']], 'meta' => []]),
    ]);

    expect($this->client->ipAddresses())->toBe(['34.194.127.46/32', '54.234.237.108/32']);

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === 'https://sandbox-api.paddle.com/ips'
        && $request->hasHeader('Authorization', 'Bearer test-api-key'));
});

it('calls the live API when sandbox is off', function () {
    config(['services.paddle.sandbox' => false]);
    Http::fake(['api.paddle.com/ips' => Http::response(['data' => ['ipv4_cidrs' => []], 'meta' => []])]);

    expect($this->client->ipAddresses())->toBe([]);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.paddle.com/ips');
});

it('creates a transaction for one price with custom data and returns its id', function () {
    Http::fake([
        'sandbox-api.paddle.com/transactions' => Http::response(['data' => ['id' => 'txn_1', 'status' => 'draft']], 201),
    ]);

    expect($this->client->createTransaction('pri_1', ['akluma_user_id' => 7, 'akluma_sig' => 'sig']))->toBe('txn_1');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->data() === [
            'items' => [['price_id' => 'pri_1', 'quantity' => 1]],
            'custom_data' => ['akluma_user_id' => 7, 'akluma_sig' => 'sig'],
        ]);
});

it('creates a portal session for one subscription and returns its links', function () {
    Http::fake([
        'sandbox-api.paddle.com/customers/ctm_1/portal-sessions' => Http::response(['data' => [
            'id' => 'cpls_1',
            'customer_id' => 'ctm_1',
            'urls' => [
                'general' => ['overview' => 'https://customer-portal.paddle.com/overview'],
                'subscriptions' => [[
                    'id' => 'sub_1',
                    'cancel_subscription' => 'https://customer-portal.paddle.com/cancel',
                    'update_subscription_payment_method' => 'https://customer-portal.paddle.com/card',
                ]],
            ],
        ]], 201),
    ]);

    expect($this->client->createPortalSession('ctm_1', 'sub_1'))->toBe([
        'overview' => 'https://customer-portal.paddle.com/overview',
        'cancel' => 'https://customer-portal.paddle.com/cancel',
        'update_payment_method' => 'https://customer-portal.paddle.com/card',
    ]);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->data() === ['subscription_ids' => ['sub_1']]);
});

it('returns only the overview link when Paddle sends no links for the subscription', function () {
    Http::fake([
        'sandbox-api.paddle.com/*' => Http::response(['data' => ['urls' => [
            'general' => ['overview' => 'https://customer-portal.paddle.com/overview'],
            'subscriptions' => [],
        ]]], 201),
    ]);

    expect($this->client->createPortalSession('ctm_1', 'sub_1'))->toBe([
        'overview' => 'https://customer-portal.paddle.com/overview',
        'cancel' => null,
        'update_payment_method' => null,
    ]);
});

it('removes a scheduled change by sending null and returns the subscription', function () {
    Http::fake([
        'sandbox-api.paddle.com/subscriptions/sub_1' => Http::response(['data' => [
            'id' => 'sub_1',
            'status' => 'active',
            'scheduled_change' => null,
            'next_billed_at' => '2026-12-04T10:00:00Z',
        ]]),
    ]);

    $subscription = $this->client->removeScheduledChange('sub_1');

    expect($subscription['next_billed_at'])->toBe('2026-12-04T10:00:00Z');

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && $request->body() === '{"scheduled_change":null}');
});

it('cancels a subscription immediately and returns the subscription', function () {
    Http::fake([
        'sandbox-api.paddle.com/subscriptions/sub_1/cancel' => Http::response(['data' => [
            'id' => 'sub_1',
            'status' => 'canceled',
            'scheduled_change' => null,
            'next_billed_at' => null,
        ]]),
    ]);

    $subscription = $this->client->cancelSubscription('sub_1');

    expect($subscription['status'])->toBe('canceled');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://sandbox-api.paddle.com/subscriptions/sub_1/cancel'
        && $request->body() === '{"effective_from":"immediately"}');
});

it('throws HttpClientException when Paddle refuses to cancel', function () {
    Http::fake(['sandbox-api.paddle.com/*' => Http::response(['error' => ['code' => 'subscription_is_canceled_action_invalid']], 400)]);

    $this->client->cancelSubscription('sub_1');
})->throws(HttpClientException::class);

it('throws HttpClientException when Paddle answers with an error', function () {
    Http::fake(['sandbox-api.paddle.com/*' => Http::response(['error' => ['code' => 'internal_error']], 500)]);

    $this->client->removeScheduledChange('sub_1');
})->throws(HttpClientException::class);

it('throws HttpClientException when Paddle cannot be reached', function () {
    Http::fake(['sandbox-api.paddle.com/*' => fn () => throw new ConnectionException('timed out')]);

    $this->client->createPortalSession('ctm_1', 'sub_1');
})->throws(HttpClientException::class);

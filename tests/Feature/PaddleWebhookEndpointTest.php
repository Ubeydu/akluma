<?php

use App\Http\Middleware\PaddleIpAllowlist;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * The Paddle webhook endpoint (#985): the signature check and the IP allowlist in front
 * of POST /webhooks/paddle. The signing helpers are in tests/Pest.php.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00', 'UTC'));
    config([
        'services.paddle.webhook_secret' => PADDLE_TEST_SECRET,
        'services.paddle.check_ips' => true,
        'services.paddle.api_key' => 'test-api-key',
    ]);
    Cache::put(PaddleIpAllowlist::CACHE_KEY, ['34.194.127.46/32', '54.234.237.108/32'], now()->addDay());
});

afterEach(function () {
    Carbon::setTestNow();
});

$body = '{"event_id":"evt_1","event_type":"transaction.completed","occurred_at":"2026-11-04T12:00:00Z","data":{}}';

it('accepts a correctly signed call from a Paddle address', function () use ($body) {
    postPaddleWebhook($body, paddleSignatureHeader($body))->assertOk();
});

it('refuses a body changed after signing', function () use ($body) {
    postPaddleWebhook(str_replace('evt_1', 'evt_2', $body), paddleSignatureHeader($body))->assertUnauthorized();
});

it('refuses a signature made with another secret', function () use ($body) {
    postPaddleWebhook($body, paddleSignatureHeader($body, secret: 'pdl_ntfset_other'))->assertUnauthorized();
});

it('refuses a signature older than five seconds', function () use ($body) {
    postPaddleWebhook($body, paddleSignatureHeader($body, now()->timestamp - 6))->assertUnauthorized();
});

it('accepts a signature five seconds old', function () use ($body) {
    postPaddleWebhook($body, paddleSignatureHeader($body, now()->timestamp - 5))->assertOk();
});

it('refuses a signature dated more than five seconds ahead', function () use ($body) {
    postPaddleWebhook($body, paddleSignatureHeader($body, now()->timestamp + 6))->assertUnauthorized();
});

it('refuses a call with no signature header', function () use ($body) {
    postPaddleWebhook($body, null)->assertUnauthorized();
});

it('refuses a malformed signature header', function (string $header) use ($body) {
    postPaddleWebhook($body, $header)->assertUnauthorized();
})->with([
    'no timestamp' => 'h1=abc',
    'no hash' => 'ts=1793793600',
    'text timestamp' => 'ts=soon;h1=abc',
    'garbage' => 'not a signature',
]);

it('accepts any matching h1 while a secret is being rotated', function () use ($body) {
    $timestamp = now()->timestamp;
    $old = hash_hmac('sha256', "{$timestamp}:{$body}", 'pdl_ntfset_old');
    $current = hash_hmac('sha256', "{$timestamp}:{$body}", PADDLE_TEST_SECRET);

    postPaddleWebhook($body, "ts={$timestamp};h1={$old};h1={$current}")->assertOk();
});

it('refuses everything when no webhook secret is configured', function () use ($body) {
    config(['services.paddle.webhook_secret' => null]);

    postPaddleWebhook($body, paddleSignatureHeader($body))->assertUnauthorized();
});

it('refuses a signed call from an address outside Paddle\'s list', function () use ($body) {
    postPaddleWebhook($body, paddleSignatureHeader($body), '203.0.113.9')->assertForbidden();
});

it('skips the address check when check_ips is off', function () use ($body) {
    config(['services.paddle.check_ips' => false]);

    postPaddleWebhook($body, paddleSignatureHeader($body), '203.0.113.9')->assertOk();
});

it('lets a signed call through and refreshes the list when none is cached', function () use ($body) {
    Cache::forget(PaddleIpAllowlist::CACHE_KEY);
    Http::fake(['sandbox-api.paddle.com/ips' => Http::response(['data' => ['ipv4_cidrs' => ['34.194.127.46/32']], 'meta' => []])]);
    $this->withoutDefer();

    postPaddleWebhook($body, paddleSignatureHeader($body), '203.0.113.9')->assertOk();

    expect(Cache::get(PaddleIpAllowlist::CACHE_KEY))->toBe(['34.194.127.46/32']);
});

it('checks the signature before the address, so an outsider gets 401', function () use ($body) {
    postPaddleWebhook($body, 'ts=1;h1=abc', '203.0.113.9')->assertUnauthorized();
});

it('answers on the fixed unlocalized address without a CSRF token or session', function () use ($body) {
    $response = postPaddleWebhook($body, paddleSignatureHeader($body));

    $response->assertOk();
    expect($response->headers->getCookies())->toBeEmpty();
});

<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/*
 * Paddle webhooks (#985): a call signed the way Paddle signs it, HMAC-SHA256 over
 * "<ts>:<raw body>" with the notification destination's secret.
 */

const PADDLE_TEST_SECRET = 'pdl_ntfset_test_secret';
const PADDLE_TEST_IP = '34.194.127.46';

function paddleSignatureHeader(string $body, ?int $timestamp = null, string $secret = PADDLE_TEST_SECRET): string
{
    $timestamp ??= now()->timestamp;

    return "ts={$timestamp};h1=".hash_hmac('sha256', "{$timestamp}:{$body}", $secret);
}

function postPaddleWebhook(string $body, ?string $signature, string $ip = PADDLE_TEST_IP): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_FLY_CLIENT_IP' => $ip];

    if ($signature !== null) {
        $server['HTTP_PADDLE_SIGNATURE'] = $signature;
    }

    return test()->call('POST', '/webhooks/paddle', [], [], [], $server, $body);
}

/**
 * @param  array<string, mixed>  $data
 */
function postSignedPaddleEvent(string $type, array $data, ?string $occurredAt = null): TestResponse
{
    $body = json_encode([
        'event_id' => 'evt_'.uniqid(),
        'event_type' => $type,
        'occurred_at' => $occurredAt ?? now()->toIso8601ZuluString(),
        'notification_id' => 'ntf_test',
        'data' => $data,
    ]);

    return postPaddleWebhook($body, paddleSignatureHeader($body));
}

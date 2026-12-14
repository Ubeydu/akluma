<?php

use App\Models\PremiumSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;

/*
 * #944. A plain throttle:N,M keys its counter by the user id alone (by the IP for a guest),
 * so every plain throttle shares one counter. The activity heartbeat filled it on every
 * page and made the verification link, the Paddle checkout, the billing buttons and Google
 * sign-in answer 429. Every throttle is now a named limiter with a counter of its own.
 */

function sendHeartbeat(?User $user = null): TestResponse
{
    $request = $user === null ? test() : test()->actingAs($user);

    return $request->postJson('/activity/heartbeat', ['seconds' => 0, 'source' => 'web']);
}

function sendHeartbeats(int $count, ?User $user = null): void
{
    foreach (range(1, $count) as $beat) {
        sendHeartbeat($user);
    }
}

function verificationLinkFor(User $user): string
{
    return URL::temporarySignedRoute(
        'localized.verification.verify.en',
        now()->addMinutes(60),
        ['locale' => 'en', 'id' => $user->id, 'hash' => sha1($user->email)]
    );
}

function paddleSandboxConfig(): void
{
    config([
        'features.premium_enforced' => true,
        'services.paddle.sandbox' => true,
        'services.paddle.api_key' => 'test-api-key',
        'services.paddle.client_token' => 'test_client_token',
        'services.paddle.prices.monthly' => 'pri_test_monthly',
        'services.paddle.prices.yearly' => 'pri_test_yearly',
    ]);
    Http::fake([
        'sandbox-api.paddle.com/transactions' => Http::response(['data' => ['id' => 'txn_created_1', 'status' => 'draft']], 201),
        'sandbox-api.paddle.com/customers/*/portal-sessions' => Http::response(['data' => ['urls' => [
            'general' => ['overview' => 'https://portal.test/overview'],
            'subscriptions' => [],
        ]]]),
    ]);
}

/**
 * Sends exactly the limit and expects no refusal, then one more and expects a 429.
 *
 * @param  Closure(int): TestResponse  $send
 */
function expectRefusalOnlyAfter(int $limit, Closure $send): void
{
    foreach (range(1, $limit) as $attempt) {
        $status = $send($attempt)->getStatusCode();
        expect($status)->not->toBe(429, "request {$attempt} of {$limit} was refused")
            ->and($status)->not->toBe(500, "request {$attempt} of {$limit} answered 500");
    }

    $send($limit + 1)->assertTooManyRequests();
}

// ──────────────────────────────────────────────────
// Heartbeats count against nothing else
// ──────────────────────────────────────────────────

test('thirty heartbeats leave the verification link working', function () {
    $user = User::factory()->unverified()->create();

    sendHeartbeats(30, $user);

    $this->actingAs($user)->get(verificationLinkFor($user))->assertRedirect('/en/dashboard?verified=1');

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

test('thirty heartbeats leave the checkout start working', function () {
    paddleSandboxConfig();
    $user = User::factory()->create(['language' => 'en']);

    sendHeartbeats(30, $user);

    $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'yearly'])
        ->assertOk()
        ->assertExactJson(['transaction_id' => 'txn_created_1']);
});

test('thirty heartbeats leave the billing portal button working', function () {
    paddleSandboxConfig();
    $user = User::factory()->create(['language' => 'en', 'timezone' => 'UTC']);
    PremiumSubscription::factory()->for($user)->create([
        'provider_subscription_id' => 'sub_mine',
        'provider_customer_id' => 'ctm_mine',
    ]);

    sendHeartbeats(30, $user);

    $this->actingAs($user)->post('/subscription/portal', ['target' => 'invoices'])->assertRedirect('https://portal.test/overview');
});

test('thirty guest heartbeats leave the Google sign-in redirect working', function () {
    sendHeartbeats(30);

    $this->get(route('auth.google.redirect', ['timezone' => 'Europe/Istanbul', 'language' => 'tr']))
        ->assertRedirectContains('accounts.google.com');
});

// ──────────────────────────────────────────────────
// Each limiter still refuses at its own limit
// ──────────────────────────────────────────────────

test('heartbeat: the 30th passes and the 31st is refused', function () {
    $user = User::factory()->create();

    expectRefusalOnlyAfter(30, fn () => sendHeartbeat($user));
});

test('heartbeat: a guest is counted by IP, 30 answer 401 and the 31st is refused', function () {
    expectRefusalOnlyAfter(30, fn () => sendHeartbeat());
});

test('verification link: the 6th passes and the 7th is refused', function () {
    $user = User::factory()->unverified()->create();
    $link = verificationLinkFor($user);

    expectRefusalOnlyAfter(6, fn () => $this->actingAs($user)->get($link));

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

test('verification link: all three localized routes share the one limiter', function () {
    $user = User::factory()->unverified()->create();
    $links = collect(['en', 'tr', 'fr'])->map(fn (string $locale) => URL::temporarySignedRoute(
        "localized.verification.verify.{$locale}",
        now()->addMinutes(60),
        ['locale' => $locale, 'id' => $user->id, 'hash' => sha1($user->email)]
    ));

    expectRefusalOnlyAfter(6, fn (int $attempt) => $this->actingAs($user)->get($links[$attempt % 3]));
});

test('checkout: the 20th passes and the 21st is refused, across start and completed', function () {
    paddleSandboxConfig();
    $user = User::factory()->create(['language' => 'en']);

    expectRefusalOnlyAfter(20, fn (int $attempt) => $attempt % 2 === 0
        ? $this->actingAs($user)->postJson('/checkout/paddle/completed', ['transaction_id' => 'txn_created_1'])
        : $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'yearly']));
});

test('subscription buttons: the 20th passes and the 21st is refused, across both buttons', function () {
    paddleSandboxConfig();
    $user = User::factory()->create(['language' => 'en', 'timezone' => 'UTC']);
    PremiumSubscription::factory()->for($user)->create([
        'provider_subscription_id' => 'sub_mine',
        'provider_customer_id' => 'ctm_mine',
    ]);

    expectRefusalOnlyAfter(20, fn (int $attempt) => $attempt % 2 === 0
        ? $this->actingAs($user)->post('/subscription/undo-cancellation')
        : $this->actingAs($user)->post('/subscription/portal', ['target' => 'invoices']));
});

test('checkout and subscription buttons do not count against each other', function () {
    paddleSandboxConfig();
    $user = User::factory()->create(['language' => 'en', 'timezone' => 'UTC']);

    foreach (range(1, 20) as $attempt) {
        $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'yearly']);
    }

    expect($this->actingAs($user)->post('/subscription/portal', ['target' => 'invoices'])->getStatusCode())->not->toBe(429);
    $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'yearly'])->assertTooManyRequests();
});

test('reminder stop: the 30th passes and the 31st is refused', function () {
    $user = User::factory()->create();
    $url = URL::signedRoute('reminder-emails.stop.confirm', ['user' => $user->id]);

    expectRefusalOnlyAfter(30, fn () => $this->post($url));
});

test('Google sign-in: redirect and callback share one counter, the 10th passes and the 11th is refused', function () {
    expectRefusalOnlyAfter(10, fn (int $attempt) => $attempt % 2 === 0
        ? $this->get(route('auth.google.callback'))
        : $this->get(route('auth.google.redirect', ['timezone' => 'Europe/Istanbul', 'language' => 'tr'])));
});

test('Paddle webhook: the 120th unsigned post is refused by the signature check and the 121st by the limiter', function () {
    config(['services.paddle.webhook_secret' => PADDLE_TEST_SECRET]);

    foreach (range(1, 120) as $attempt) {
        expect(postPaddleWebhook('{}', null)->getStatusCode())->toBe(401, "post {$attempt}");
    }

    postPaddleWebhook('{}', null)->assertTooManyRequests();
});

test('Paddle webhook: a correctly signed post still answers 200 through the named limiter', function () {
    config(['services.paddle.webhook_secret' => PADDLE_TEST_SECRET, 'services.paddle.check_ips' => false, 'services.paddle.api_key' => 'test-api-key']);
    $body = '{"event_id":"evt_944","event_type":"transaction.completed","occurred_at":"'.now()->toIso8601ZuluString().'","data":{}}';

    postPaddleWebhook($body, paddleSignatureHeader($body))->assertOk();
});

test('auth runs before the limiter: a guest is never counted on the user-keyed routes', function () {
    $user = User::factory()->unverified()->create();
    $link = verificationLinkFor($user);

    foreach (range(1, 25) as $attempt) {
        $this->postJson('/checkout/paddle', ['plan' => 'yearly'])->assertUnauthorized();
        $this->postJson('/subscription/portal')->assertUnauthorized();
        expect($this->get($link)->getStatusCode())->toBe(302);
    }
});

<?php

use App\Models\PremiumGrant;
use App\Models\PremiumSubscription;
use App\Models\User;
use App\Services\PaddleCheckoutGuard;
use App\Services\PaddleCustomData;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Buy through the server (#985, layer A against paying twice): the server decides whether
 * a checkout may start, creates its transaction with the signed custom data, hands the same
 * transaction to every click on that plan for 30 minutes, and refuses a new checkout while
 * a completed one waits for its webhook.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00', 'UTC'));
    config([
        'features.premium_enforced' => true,
        'services.paddle.sandbox' => true,
        'services.paddle.api_key' => 'test-api-key',
        'services.paddle.client_token' => 'test_client_token',
        'services.paddle.webhook_secret' => PADDLE_TEST_SECRET,
        'services.paddle.check_ips' => false,
        'services.paddle.prices.monthly' => 'pri_test_monthly',
        'services.paddle.prices.yearly' => 'pri_test_yearly',
    ]);
    $this->transactionNumber = 0;
    Http::fake(['sandbox-api.paddle.com/transactions' => function () {
        $this->transactionNumber++;

        return Http::response(['data' => ['id' => 'txn_created_'.$this->transactionNumber, 'status' => 'draft']], 201);
    }]);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('creates a transaction for the plan with the signed custom data', function () {
    $user = User::factory()->create(['language' => 'en']);

    $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'yearly'])
        ->assertOk()
        ->assertExactJson(['transaction_id' => 'txn_created_1']);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://sandbox-api.paddle.com/transactions'
        && $request['items'] === [['price_id' => 'pri_test_yearly', 'quantity' => 1]]
        && $request['custom_data'] === app(PaddleCustomData::class)->forUser($user));
});

it('hands the same transaction to every click on a plan for 30 minutes', function () {
    $user = User::factory()->create(['language' => 'en']);

    $first = $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'monthly'])->json('transaction_id');
    $second = $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'monthly'])->json('transaction_id');
    $yearly = $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'yearly'])->json('transaction_id');

    Carbon::setTestNow(now()->addMinutes(31));
    $later = $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'monthly'])->json('transaction_id');

    expect($second)->toBe($first)
        ->and($yearly)->not->toBe($first)
        ->and($later)->not->toBe($first);
    Http::assertSentCount(3);
});

it('refuses a checkout to anyone with a running subscription or an endless gift', function (Closure $arrange) {
    $user = User::factory()->create(['language' => 'en']);
    $arrange($user);

    $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'monthly'])
        ->assertConflict()
        ->assertJson(['message' => 'You already have a subscription. Reload the page to see it.']);

    Http::assertNothingSent();
})->with([
    'renewing' => [fn (User $user) => PremiumSubscription::factory()->for($user)->create()],
    'cancelling' => [fn (User $user) => PremiumSubscription::factory()->cancelling()->for($user)->create()],
    'past due' => [fn (User $user) => PremiumSubscription::factory()->pastDue()->for($user)->create()],
    'paused' => [fn (User $user) => PremiumSubscription::factory()->paused()->for($user)->create()],
    'endless gift' => [fn (User $user) => PremiumGrant::factory()->gift()->lifetime()->for($user)->create()],
]);

it('lets a dated gift holder start a checkout', function () {
    $user = User::factory()->create(['language' => 'en']);
    PremiumGrant::factory()->gift()->for($user)->create();

    $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'monthly'])->assertOk();
});

it('refuses a new checkout while a completed one waits for its webhook', function () {
    $user = User::factory()->create(['language' => 'en']);
    $transactionId = $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'monthly'])->json('transaction_id');

    $this->actingAs($user)->postJson('/checkout/paddle/completed', ['transaction_id' => $transactionId])
        ->assertOk()
        ->assertJson(['pending' => true]);

    $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'yearly'])
        ->assertConflict()
        ->assertJson(['message' => 'Your payment is being processed. Premium will be active in a moment.']);
});

it('marks a payment pending only for a transaction made for this user', function () {
    $owner = User::factory()->create(['language' => 'en']);
    $other = User::factory()->create(['language' => 'en']);
    $transactionId = $this->actingAs($owner)->postJson('/checkout/paddle', ['plan' => 'monthly'])->json('transaction_id');

    $this->actingAs($other)->postJson('/checkout/paddle/completed', ['transaction_id' => $transactionId])
        ->assertUnprocessable();
    $this->actingAs($other)->postJson('/checkout/paddle/completed', ['transaction_id' => 'txn_made_up'])
        ->assertUnprocessable();

    expect(app(PaddleCheckoutGuard::class)->isPending($other))->toBeFalse();
});

it('lets the pending note expire after 30 minutes', function () {
    $user = User::factory()->create(['language' => 'en']);
    $transactionId = $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'monthly'])->json('transaction_id');
    $this->actingAs($user)->postJson('/checkout/paddle/completed', ['transaction_id' => $transactionId]);

    Carbon::setTestNow(now()->addMinutes(31));

    $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'monthly'])->assertOk();
});

it('clears the pending note and the remembered transactions when the webhook records the payment', function () {
    $user = User::factory()->create(['language' => 'en']);
    $transactionId = $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'monthly'])->json('transaction_id');
    $this->actingAs($user)->postJson('/checkout/paddle/completed', ['transaction_id' => $transactionId]);

    postSignedPaddleEvent('transaction.completed', [
        'id' => $transactionId,
        'subscription_id' => 'sub_1',
        'custom_data' => app(PaddleCustomData::class)->forUser($user),
        'billing_period' => ['starts_at' => '2026-11-04T12:00:00Z', 'ends_at' => '2026-12-04T12:00:00Z'],
        'items' => [['price' => ['id' => 'pri_test_monthly']]],
    ])->assertOk();

    expect(app(PaddleCheckoutGuard::class)->isPending($user))->toBeFalse();
});

it('says Paddle could not be reached when the transaction cannot be created', function () {
    Http::fake(['sandbox-api.paddle.com/*' => fn () => throw new ConnectionException('timed out')]);

    $this->actingAs(User::factory()->create(['language' => 'en']))->postJson('/checkout/paddle', ['plan' => 'monthly'])
        ->assertServiceUnavailable()
        ->assertJson(['message' => 'Paddle could not be reached. Please try again later.']);
});

it('refuses when no price is configured, a bad plan, a guest, or the switch is off', function () {
    $user = User::factory()->create(['language' => 'en']);

    $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'lifetime'])->assertUnprocessable();

    config(['services.paddle.prices.yearly' => null]);
    $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'yearly'])->assertServiceUnavailable();

    config(['features.premium_enforced' => false]);
    $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'monthly'])->assertNotFound();

    auth()->logout();
    $this->postJson('/checkout/paddle', ['plan' => 'monthly'])->assertUnauthorized();
});

it('answers in the user\'s language', function () {
    $user = User::factory()->create(['language' => 'fr']);
    PremiumSubscription::factory()->for($user)->create();

    $this->actingAs($user)->postJson('/checkout/paddle', ['plan' => 'monthly'])
        ->assertJson(['message' => 'Vous avez déjà un abonnement. Rechargez la page pour le voir.']);
});

it('loads Paddle.js only where this viewer may buy, or for a payment link', function (Closure $arrange, string $path, bool $loads) {
    $arrange();

    $content = $this->get($path)->assertOk()->getContent();

    expect(str_contains($content, 'cdn.paddle.com/paddle/v2/paddle.js'))->toBe($loads)
        ->and(str_contains($content, 'id="paddle-checkout-config"'))->toBe($loads);
})->with([
    'signed in, may buy' => [fn () => test()->actingAs(User::factory()->create(['language' => 'en'])), '/en/pricing', true],
    'renewing subscriber' => [function () {
        $user = User::factory()->create(['language' => 'en']);
        PremiumSubscription::factory()->for($user)->create();
        test()->actingAs($user);
    }, '/en/pricing', false],
    'guest' => [fn () => null, '/en/pricing', false],
    'guest with a payment link' => [fn () => null, '/en/pricing?_ptxn=txn_card_update', true],
    'switch off' => [fn () => config(['features.premium_enforced' => false]), '/en/pricing?_ptxn=txn_card_update', false],
]);

it('passes the public client token, the sandbox flag and the thank-you page to the script', function () {
    $content = $this->actingAs(User::factory()->create(['language' => 'en']))->get('/fr/tarifs')->getContent();

    expect($content)->toContain('data-client-token="test_client_token"')
        ->and($content)->toContain('data-sandbox="1"')
        ->and($content)->toContain('data-locale="fr"')
        ->and($content)->toContain('data-success-url="'.url('/fr/premium/merci').'"')
        ->and($content)->not->toContain('test-api-key');
});

it('shows the thank-you page without claiming Premium is active', function (string $path, string $line) {
    $this->actingAs(User::factory()->create(['language' => 'en']))
        ->get($path)
        ->assertOk()
        ->assertSee($line);
})->with([
    'en' => ['/en/premium/thank-you', 'Thanks. Premium will be active in a moment.'],
    'tr' => ['/tr/premium/tesekkurler', 'Teşekkürler. Premium birazdan açılacak.'],
    'fr' => ['/fr/premium/merci', 'Merci. Premium sera actif dans un instant.'],
]);

it('sends a guest from the thank-you page to login', function () {
    $this->get('/en/premium/thank-you')->assertRedirect();
});

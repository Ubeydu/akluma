<?php

use App\Enums\PremiumGrantSource;
use App\Enums\PremiumStanding;
use App\Enums\PremiumSubscriptionStatus;
use App\Jobs\CancelRefundedPaddleSubscriptionJob;
use App\Mail\PaddleDuplicateSubscriptionAlert;
use App\Models\PremiumGrant;
use App\Models\PremiumSubscription;
use App\Models\User;
use App\Services\PaddleCustomData;
use App\Services\PremiumGrantService;
use App\Services\PremiumStandingService;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/*
 * Paddle purchases and refunds through the webhook (#985): transaction.completed writes
 * one Purchase grant per paid period, an approved full refund or a won chargeback revokes
 * that period, and a second subscription for the same user alerts the admin. Every call
 * is signed with the test secret by the helpers in tests/Pest.php.
 */

const MONTHLY_PRICE = 'pri_test_monthly';
const YEARLY_PRICE = 'pri_test_yearly';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00', 'UTC'));
    config([
        'services.paddle.webhook_secret' => PADDLE_TEST_SECRET,
        'services.paddle.check_ips' => false,
        'services.paddle.prices.monthly' => MONTHLY_PRICE,
        'services.paddle.prices.yearly' => YEARLY_PRICE,
    ]);
    Mail::fake();
    Http::preventStrayRequests();
    Http::fake(['sandbox-api.paddle.com/subscriptions/*/cancel' => Http::response(['data' => ['status' => 'canceled', 'next_billed_at' => null]])]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function paddleTransaction(array $overrides = []): array
{
    return array_replace([
        'id' => 'txn_first',
        'status' => 'completed',
        'origin' => 'api',
        'customer_id' => 'ctm_1',
        'subscription_id' => 'sub_1',
        'custom_data' => null,
        'billing_period' => ['starts_at' => '2026-11-04T12:00:00.000000Z', 'ends_at' => '2026-12-04T12:00:00.000000Z'],
        'items' => [['price' => ['id' => MONTHLY_PRICE], 'quantity' => 1]],
        'payments' => [['method_details' => ['card' => ['cardholder_name' => 'Pat Example', 'last4' => '3184']]]],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function paddleAdjustment(array $overrides = []): array
{
    return array_replace([
        'id' => 'adj_1',
        'action' => 'refund',
        'type' => 'full',
        'status' => 'approved',
        'transaction_id' => 'txn_first',
        'subscription_id' => 'sub_1',
    ], $overrides);
}

function signedFor(User $user): array
{
    return app(PaddleCustomData::class)->forUser($user);
}

it('records a first purchase as a Purchase grant for the user named in the signed custom data', function () {
    $user = User::factory()->create();

    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]))->assertOk();

    $grant = PremiumGrant::query()->sole();
    expect($grant->user_id)->toBe($user->id)
        ->and($grant->source)->toBe(PremiumGrantSource::Purchase)
        ->and($grant->provider)->toBe('paddle')
        ->and($grant->provider_reference)->toBe('txn_first')
        ->and($grant->provider_subscription_id)->toBe('sub_1')
        ->and($grant->starts_at->toIso8601ZuluString())->toBe('2026-11-04T12:00:00Z')
        ->and($grant->ends_at->toIso8601ZuluString())->toBe('2026-12-04T12:00:00Z')
        ->and($user->fresh()->hasPremium())->toBeTrue();
});

it('records a yearly purchase too', function () {
    $user = User::factory()->create();

    postSignedPaddleEvent('transaction.completed', paddleTransaction([
        'custom_data' => signedFor($user),
        'items' => [['price' => ['id' => YEARLY_PRICE], 'quantity' => 1]],
    ]))->assertOk();

    expect(PremiumGrant::query()->count())->toBe(1);
});

it('records a renewal for the user of the earlier grant, without needing custom data', function () {
    $user = User::factory()->create();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]));

    postSignedPaddleEvent('transaction.completed', paddleTransaction([
        'id' => 'txn_renewal',
        'origin' => 'subscription_recurring',
        'custom_data' => ['akluma_user_id' => $user->id, 'akluma_sig' => 'signed-with-an-old-app-key'],
        'billing_period' => ['starts_at' => '2026-12-04T12:00:00Z', 'ends_at' => '2027-01-04T12:00:00Z'],
    ]))->assertOk();

    expect(PremiumGrant::query()->where('user_id', $user->id)->count())->toBe(2);
});

it('writes nothing new for a repeated event', function () {
    $user = User::factory()->create();
    $transaction = paddleTransaction(['custom_data' => signedFor($user)]);

    postSignedPaddleEvent('transaction.completed', $transaction)->assertOk();
    postSignedPaddleEvent('transaction.completed', $transaction)->assertOk();

    expect(PremiumGrant::query()->count())->toBe(1);
});

it('ignores a transaction with no Premium price', function () {
    $user = User::factory()->create();

    postSignedPaddleEvent('transaction.completed', paddleTransaction([
        'custom_data' => signedFor($user),
        'items' => [['price' => ['id' => 'pri_something_else'], 'quantity' => 1]],
    ]))->assertOk();

    expect(PremiumGrant::query()->count())->toBe(0);
});

it('ignores a one-time payment with no subscription', function () {
    $user = User::factory()->create();

    postSignedPaddleEvent('transaction.completed', paddleTransaction([
        'custom_data' => signedFor($user),
        'subscription_id' => null,
    ]))->assertOk();

    expect(PremiumGrant::query()->count())->toBe(0);
});

it('writes no grant and logs an error when the custom data is not ours', function (?array $customData) {
    Log::spy();

    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => $customData]))->assertOk();

    expect(PremiumGrant::query()->count())->toBe(0);
    Log::shouldHaveReceived('log')->withArgs(fn ($level, $message) => $level === 'error' && str_contains($message, 'no Akluma user'));
})->with([
    'missing' => [null],
    'unsigned' => [['akluma_user_id' => 1]],
    'wrong signature' => [['akluma_user_id' => 1, 'akluma_sig' => 'forged']],
]);

it('writes no grant when the user no longer exists', function () {
    $user = User::factory()->create();
    $customData = signedFor($user);
    $user->delete();

    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => $customData]))->assertOk();

    expect(PremiumGrant::query()->count())->toBe(0);
});

it('asks Paddle to retry when the payment has no billing period', function () {
    $user = User::factory()->create();

    postSignedPaddleEvent('transaction.completed', paddleTransaction([
        'custom_data' => signedFor($user),
        'billing_period' => null,
    ]))->assertServerError();

    expect(PremiumGrant::query()->count())->toBe(0);
});

it('never writes the buyer\'s name or card into the log', function () {
    $user = User::factory()->create();
    $logged = [];
    Log::listen(function ($message) use (&$logged) {
        $logged[] = $message->message.' '.json_encode($message->context);
    });

    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]));
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['id' => 'txn_other', 'custom_data' => null, 'subscription_id' => 'sub_other']));

    expect($logged)->not->toBeEmpty()
        ->and(implode("\n", $logged))->not->toContain('Pat Example')
        ->and(implode("\n", $logged))->not->toContain('3184');
});

it('emails the admin when a user starts a second subscription while one is still paid', function () {
    $user = User::factory()->create();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]));

    postSignedPaddleEvent('transaction.completed', paddleTransaction([
        'id' => 'txn_second',
        'subscription_id' => 'sub_2',
        'custom_data' => signedFor($user),
    ]))->assertOk();

    Mail::assertQueued(PaddleDuplicateSubscriptionAlert::class, fn ($mail) => $mail->hasTo(config('mail.admin_address'))
        && $mail->userId === $user->id
        && $mail->subscriptionId === 'sub_2'
        && $mail->otherSubscriptionId === 'sub_1');
    expect(PremiumGrant::query()->where('user_id', $user->id)->count())->toBe(2);
});

it('does not alert for a renewal, a gift holder or a subscription that has ended', function () {
    $renewing = User::factory()->create();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($renewing)]));
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['id' => 'txn_renewal', 'custom_data' => null]));

    $giftHolder = User::factory()->create();
    PremiumGrant::factory()->gift()->for($giftHolder)->create();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['id' => 'txn_gift', 'subscription_id' => 'sub_gift', 'custom_data' => signedFor($giftHolder)]));

    $returning = User::factory()->create();
    PremiumGrant::factory()->purchase()->expired()->for($returning)->create(['provider_subscription_id' => 'sub_old']);
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['id' => 'txn_back', 'subscription_id' => 'sub_back', 'custom_data' => signedFor($returning)]));

    Mail::assertNothingQueued();
});

it('revokes only the refunded period on an approved full refund', function (string $type) {
    $user = User::factory()->create();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]));
    postSignedPaddleEvent('transaction.completed', paddleTransaction([
        'id' => 'txn_renewal',
        'billing_period' => ['starts_at' => '2026-12-04T12:00:00Z', 'ends_at' => '2027-01-04T12:00:00Z'],
    ]));

    postSignedPaddleEvent($type, paddleAdjustment(['transaction_id' => 'txn_renewal']))->assertOk();

    $renewal = PremiumGrant::query()->where('provider_reference', 'txn_renewal')->sole();
    $first = PremiumGrant::query()->where('provider_reference', 'txn_first')->sole();
    expect($renewal->revoked_at)->not->toBeNull()
        ->and($renewal->revoke_reason)->toBe('refund')
        ->and($first->revoked_at)->toBeNull();
})->with(['adjustment.created', 'adjustment.updated']);

it('revokes on a full refund made in the dashboard, which Paddle sends as partial with a full item', function () {
    $user = User::factory()->create();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]));
    postSignedPaddleEvent('transaction.completed', paddleTransaction([
        'id' => 'txn_renewal',
        'billing_period' => ['starts_at' => '2026-12-04T12:00:00Z', 'ends_at' => '2027-01-04T12:00:00Z'],
    ]));

    postSignedPaddleEvent('adjustment.updated', paddleAdjustment([
        'transaction_id' => 'txn_renewal',
        'type' => 'partial',
        'items' => [['id' => 'adjitm_1', 'type' => 'full', 'amount' => '299', 'item_id' => 'txnitm_1', 'proration' => null]],
    ]))->assertOk();

    $renewal = PremiumGrant::query()->where('provider_reference', 'txn_renewal')->sole();
    expect($renewal->revoked_at)->not->toBeNull()
        ->and($renewal->revoke_reason)->toBe('refund')
        ->and(PremiumGrant::query()->where('provider_reference', 'txn_first')->sole()->revoked_at)->toBeNull();
});

it('revokes on a chargeback whatever its type, unless it was rejected or reversed', function (string $status, bool $revoked) {
    $user = User::factory()->create();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]));

    postSignedPaddleEvent('adjustment.created', paddleAdjustment(['action' => 'chargeback', 'type' => 'partial', 'status' => $status]))->assertOk();

    $grant = PremiumGrant::query()->sole();
    expect($grant->revoked_at !== null)->toBe($revoked);
    if ($revoked) {
        expect($grant->revoke_reason)->toBe('chargeback');
    }
})->with([
    'approved' => ['approved', true],
    'pending' => ['pending_approval', true],
    'rejected' => ['rejected', false],
    'reversed' => ['reversed', false],
]);

it('changes nothing for a pending, rejected or partial refund, or another action', function (array $adjustment) {
    $user = User::factory()->create();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]));

    postSignedPaddleEvent('adjustment.created', paddleAdjustment($adjustment))->assertOk();

    expect(PremiumGrant::query()->sole()->revoked_at)->toBeNull();
})->with([
    'pending refund' => [['status' => 'pending_approval']],
    'rejected refund' => [['status' => 'rejected']],
    'partial refund' => [['type' => 'partial']],
    'partial refund of the item' => [['type' => 'partial', 'items' => [['id' => 'adjitm_1', 'type' => 'partial', 'amount' => '100', 'item_id' => 'txnitm_1']]]],
    'pending dashboard refund' => [['type' => 'partial', 'status' => 'pending_approval', 'items' => [['id' => 'adjitm_1', 'type' => 'full', 'amount' => '299', 'item_id' => 'txnitm_1']]]],
    'chargeback reversed' => [['action' => 'chargeback_reverse']],
    'credit' => [['action' => 'credit']],
    'chargeback warning' => [['action' => 'chargeback_warning']],
]);

it('asks Paddle to retry a refund that arrives before its payment, then records both', function () {
    $user = User::factory()->create();

    postSignedPaddleEvent('adjustment.created', paddleAdjustment())->assertServerError();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]))->assertOk();
    postSignedPaddleEvent('adjustment.created', paddleAdjustment())->assertOk();

    expect(PremiumGrant::query()->sole()->revoked_at)->not->toBeNull();
});

it('stops retrying a refund for a payment Akluma never recorded after an hour', function () {
    postSignedPaddleEvent('adjustment.created', paddleAdjustment(), now()->subMinutes(61)->toIso8601ZuluString())->assertOk();
    postSignedPaddleEvent('adjustment.created', paddleAdjustment(), now()->subMinutes(59)->toIso8601ZuluString())->assertServerError();
});

it('acknowledges other events and bodies that are not events', function () {
    postSignedPaddleEvent('subscription.created', ['id' => 'sub_1'])->assertOk();

    postPaddleWebhook('not json', paddleSignatureHeader('not json'))->assertOk();

    expect(PremiumGrant::query()->count())->toBe(0);
});

it('queues the cancel when a refund leaves the subscription with no paid period', function (array $adjustment) {
    Queue::fake();
    $user = User::factory()->create();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]));

    postSignedPaddleEvent('adjustment.updated', paddleAdjustment($adjustment))->assertOk();

    Queue::assertPushed(CancelRefundedPaddleSubscriptionJob::class, fn (CancelRefundedPaddleSubscriptionJob $job) => $job->subscriptionId === 'sub_1'
        && $job->userId === $user->id);
})->with([
    'approved refund' => [[]],
    'refund with no subscription id, found through the grant' => [['subscription_id' => null]],
    'chargeback' => [['action' => 'chargeback', 'status' => 'pending_approval']],
]);

it('queues the cancel even when the user also holds a gift', function () {
    Queue::fake();
    $user = User::factory()->create();
    app(PremiumGrantService::class)->grantGift($user, now()->subMonth(), now()->addYear(), 'launch-2026');
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]));

    postSignedPaddleEvent('adjustment.updated', paddleAdjustment())->assertOk();

    Queue::assertPushed(CancelRefundedPaddleSubscriptionJob::class);
});

it('leaves the subscription renewing when an older payment is refunded while a later one remains', function () {
    Queue::fake();
    $user = User::factory()->create();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]));
    postSignedPaddleEvent('transaction.completed', paddleTransaction([
        'id' => 'txn_renewal',
        'billing_period' => ['starts_at' => '2026-12-04T12:00:00Z', 'ends_at' => '2027-01-04T12:00:00Z'],
    ]));

    postSignedPaddleEvent('adjustment.updated', paddleAdjustment(['transaction_id' => 'txn_first']))->assertOk();

    Queue::assertNotPushed(CancelRefundedPaddleSubscriptionJob::class);
});

it('queues no cancel for an adjustment that revokes nothing', function (array $adjustment) {
    Queue::fake();
    $user = User::factory()->create();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]));

    postSignedPaddleEvent('adjustment.created', paddleAdjustment($adjustment))->assertOk();

    Queue::assertNotPushed(CancelRefundedPaddleSubscriptionJob::class);
})->with([
    'pending refund' => [['status' => 'pending_approval']],
    'partial refund' => [['type' => 'partial']],
    'rejected chargeback' => [['action' => 'chargeback', 'status' => 'rejected']],
]);

it('cancels the refunded subscription so the pages show no Premium with Buy', function () {
    $user = User::factory()->create();
    postSignedPaddleEvent('transaction.completed', paddleTransaction(['custom_data' => signedFor($user)]));
    PremiumSubscription::factory()->for($user)->create(['provider_subscription_id' => 'sub_1']);
    expect(app(PremiumStandingService::class)->for($user)['standing'])->toBe(PremiumStanding::Renewing);

    postSignedPaddleEvent('adjustment.updated', paddleAdjustment())->assertOk();

    Http::assertSent(fn (Request $request) => $request->url() === 'https://sandbox-api.paddle.com/subscriptions/sub_1/cancel');
    $standing = app(PremiumStandingService::class)->for($user)['standing'];
    expect(PremiumSubscription::query()->sole()->status)->toBe(PremiumSubscriptionStatus::Canceled)
        ->and($standing)->toBe(PremiumStanding::None)
        ->and($standing->canBuy())->toBeTrue()
        ->and($user->hasPremium())->toBeFalse();
});

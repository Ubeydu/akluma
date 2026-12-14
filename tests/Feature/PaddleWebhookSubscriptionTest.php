<?php

use App\Enums\PremiumSubscriptionStatus;
use App\Models\PremiumGrant;
use App\Models\PremiumSubscription;
use App\Models\User;
use App\Services\PaddleCustomData;
use Carbon\Carbon;

/*
 * Paddle subscription events through the webhook (#985): every subscription.* event keeps
 * one premium_subscriptions row up to date for the pages' wording, skips events older
 * than the row, and never changes who has Premium.
 */

const SUB_MONTHLY_PRICE = 'pri_test_monthly';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00', 'UTC'));
    config([
        'services.paddle.webhook_secret' => PADDLE_TEST_SECRET,
        'services.paddle.check_ips' => false,
        'services.paddle.prices.monthly' => SUB_MONTHLY_PRICE,
        'services.paddle.prices.yearly' => 'pri_test_yearly',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function paddleSubscription(array $overrides = []): array
{
    return array_replace([
        'id' => 'sub_1',
        'status' => 'active',
        'customer_id' => 'ctm_1',
        'custom_data' => null,
        'next_billed_at' => '2026-12-04T12:00:00Z',
        'scheduled_change' => null,
        'current_billing_period' => ['starts_at' => '2026-11-04T12:00:00Z', 'ends_at' => '2026-12-04T12:00:00Z'],
        'items' => [['price' => ['id' => SUB_MONTHLY_PRICE], 'quantity' => 1]],
    ], $overrides);
}

function subscriptionFor(User $user, array $overrides = []): array
{
    return paddleSubscription(['custom_data' => app(PaddleCustomData::class)->forUser($user), ...$overrides]);
}

function at(string $time): string
{
    return Carbon::parse($time, 'UTC')->toIso8601ZuluString();
}

it('creates the row from subscription.created with the signed custom data', function () {
    $user = User::factory()->create();

    postSignedPaddleEvent('subscription.created', subscriptionFor($user))->assertOk();

    $row = PremiumSubscription::query()->sole();
    expect($row->user_id)->toBe($user->id)
        ->and($row->provider)->toBe('paddle')
        ->and($row->provider_subscription_id)->toBe('sub_1')
        ->and($row->provider_customer_id)->toBe('ctm_1')
        ->and($row->status)->toBe(PremiumSubscriptionStatus::Active)
        ->and($row->next_billed_at->toIso8601ZuluString())->toBe('2026-12-04T12:00:00Z')
        ->and($row->scheduled_cancel_at)->toBeNull()
        ->and($row->last_event_at->toIso8601ZuluString())->toBe('2026-11-04T12:00:00Z');
});

it('finds the user through an earlier grant when the custom data is not ours', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->purchase()->for($user)->create(['provider_subscription_id' => 'sub_1']);

    postSignedPaddleEvent('subscription.updated', paddleSubscription(['custom_data' => ['akluma_user_id' => $user->id, 'akluma_sig' => 'old-key']]))->assertOk();

    expect(PremiumSubscription::query()->sole()->user_id)->toBe($user->id);
});

it('writes nothing for an unknown user, another price or an unknown status', function (array $subscription) {
    postSignedPaddleEvent('subscription.updated', paddleSubscription($subscription))->assertOk();

    expect(PremiumSubscription::query()->count())->toBe(0);
})->with([
    'unknown user' => [[]],
    'another price' => [['items' => [['price' => ['id' => 'pri_other']]]]],
    'trialing' => [['status' => 'trialing']],
]);

it('records a scheduled cancellation and when it was first seen', function () {
    $user = User::factory()->create();
    postSignedPaddleEvent('subscription.created', subscriptionFor($user), at('2026-11-04 12:00'));

    $cancelled = subscriptionFor($user, [
        'next_billed_at' => null,
        'scheduled_change' => ['action' => 'cancel', 'effective_at' => '2026-12-04T12:00:00Z', 'resume_at' => null],
    ]);
    postSignedPaddleEvent('subscription.updated', $cancelled, at('2026-11-10 09:00'))->assertOk();
    postSignedPaddleEvent('subscription.updated', $cancelled, at('2026-11-12 09:00'))->assertOk();

    $row = PremiumSubscription::query()->sole();
    expect($row->scheduled_cancel_at->toIso8601ZuluString())->toBe('2026-12-04T12:00:00Z')
        ->and($row->cancel_requested_at->toIso8601ZuluString())->toBe('2026-11-10T09:00:00Z')
        ->and($row->next_billed_at)->toBeNull();
});

it('clears the cancellation when it is undone', function () {
    $user = User::factory()->create();
    postSignedPaddleEvent('subscription.updated', subscriptionFor($user, [
        'scheduled_change' => ['action' => 'cancel', 'effective_at' => '2026-12-04T12:00:00Z'],
    ]), at('2026-11-10 09:00'));

    postSignedPaddleEvent('subscription.updated', subscriptionFor($user), at('2026-11-11 09:00'))->assertOk();

    $row = PremiumSubscription::query()->sole();
    expect($row->scheduled_cancel_at)->toBeNull()
        ->and($row->cancel_requested_at)->toBeNull()
        ->and($row->next_billed_at->toIso8601ZuluString())->toBe('2026-12-04T12:00:00Z');
});

it('ignores a scheduled pause, which is not a cancellation', function () {
    $user = User::factory()->create();

    postSignedPaddleEvent('subscription.updated', subscriptionFor($user, [
        'scheduled_change' => ['action' => 'pause', 'effective_at' => '2026-12-04T12:00:00Z'],
    ]))->assertOk();

    expect(PremiumSubscription::query()->sole()->scheduled_cancel_at)->toBeNull();
});

it('keeps the date the payment first failed through later failed retries', function () {
    $user = User::factory()->create();
    postSignedPaddleEvent('subscription.created', subscriptionFor($user), at('2026-11-04 12:00'));

    postSignedPaddleEvent('subscription.past_due', subscriptionFor($user, ['status' => 'past_due']), at('2026-12-04 12:05'))->assertOk();
    postSignedPaddleEvent('subscription.updated', subscriptionFor($user, ['status' => 'past_due']), at('2026-12-07 12:05'))->assertOk();

    $row = PremiumSubscription::query()->sole();
    expect($row->status)->toBe(PremiumSubscriptionStatus::PastDue)
        ->and($row->past_due_since->toIso8601ZuluString())->toBe('2026-12-04T12:05:00Z');

    postSignedPaddleEvent('subscription.updated', subscriptionFor($user), at('2026-12-08 12:05'))->assertOk();

    expect($row->fresh()->past_due_since)->toBeNull()
        ->and($row->fresh()->status)->toBe(PremiumSubscriptionStatus::Active);
});

it('records paused and canceled subscriptions', function (string $event, string $status, PremiumSubscriptionStatus $expected) {
    $user = User::factory()->create();

    postSignedPaddleEvent($event, subscriptionFor($user, ['status' => $status, 'next_billed_at' => null]))->assertOk();

    expect(PremiumSubscription::query()->sole()->status)->toBe($expected);
})->with([
    ['subscription.paused', 'paused', PremiumSubscriptionStatus::Paused],
    ['subscription.canceled', 'canceled', PremiumSubscriptionStatus::Canceled],
]);

it('skips an event older than the last one applied', function () {
    $user = User::factory()->create();
    postSignedPaddleEvent('subscription.canceled', subscriptionFor($user, ['status' => 'canceled', 'next_billed_at' => null]), at('2026-12-04 12:00'));

    postSignedPaddleEvent('subscription.updated', subscriptionFor($user), at('2026-11-20 12:00'))->assertOk();

    $row = PremiumSubscription::query()->sole();
    expect($row->status)->toBe(PremiumSubscriptionStatus::Canceled)
        ->and($row->last_event_at->toIso8601ZuluString())->toBe('2026-12-04T12:00:00Z');
});

it('keeps one row per subscription for a user who subscribes again later', function () {
    $user = User::factory()->create();
    postSignedPaddleEvent('subscription.canceled', subscriptionFor($user, ['status' => 'canceled', 'next_billed_at' => null]), at('2026-10-04 12:00'));

    postSignedPaddleEvent('subscription.created', subscriptionFor($user, ['id' => 'sub_2']))->assertOk();

    expect($user->premiumSubscriptions()->count())->toBe(2)
        ->and($user->premiumSubscriptions()->where('provider_subscription_id', 'sub_2')->sole()->status)->toBe(PremiumSubscriptionStatus::Active);
});

it('never gives or takes Premium', function () {
    $user = User::factory()->create();

    postSignedPaddleEvent('subscription.created', subscriptionFor($user))->assertOk();

    expect($user->fresh()->hasPremium())->toBeFalse();

    PremiumGrant::factory()->purchase()->for($user)->create(['provider_subscription_id' => 'sub_1']);
    postSignedPaddleEvent('subscription.canceled', subscriptionFor($user, ['status' => 'canceled', 'next_billed_at' => null]))->assertOk();

    expect($user->fresh()->hasPremium())->toBeTrue();
});

it('stores a time sent with another offset as the same moment', function () {
    $user = User::factory()->create();

    postSignedPaddleEvent('subscription.created', subscriptionFor($user, ['next_billed_at' => '2026-12-04T15:00:00+03:00']))->assertOk();

    expect(PremiumSubscription::query()->sole()->next_billed_at->toIso8601ZuluString())->toBe('2026-12-04T12:00:00Z');
});

it('removes the rows with the user', function () {
    $user = User::factory()->create();
    postSignedPaddleEvent('subscription.created', subscriptionFor($user));

    $user->delete();

    expect(PremiumSubscription::query()->count())->toBe(0);
});

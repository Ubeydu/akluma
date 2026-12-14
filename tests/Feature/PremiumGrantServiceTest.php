<?php

use App\Enums\PremiumGrantSource;
use App\Models\PremiumGrant;
use App\Models\User;
use App\Services\PremiumGrantService;
use Carbon\Carbon;

/*
 * PremiumGrantService (#984), the only writer of premium_grants: gifts from the owner,
 * and the purchase and refund methods the payment webhook (#985) calls.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-03 12:00:00', 'UTC'));
    $this->service = app(PremiumGrantService::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('grants a gift with its campaign, giver and note', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    $grant = $this->service->grantGift($user, now(), now()->addMonthNoOverflow(), 'x-thread-nov', $admin, 'Thanks');

    expect($grant->source)->toBe(PremiumGrantSource::Gift)
        ->and($grant->campaign)->toBe('x-thread-nov')
        ->and($grant->granted_by)->toBe($admin->id)
        ->and($grant->note)->toBe('Thanks')
        ->and($grant->provider)->toBeNull()
        ->and($user->hasPremium())->toBeTrue();
});

it('grants a gift with no end', function () {
    $user = User::factory()->create();

    $grant = $this->service->grantGift($user, now(), null, 'friends');

    expect($grant->ends_at)->toBeNull()
        ->and($user->hasPremium())->toBeTrue();
});

it('refuses a gift without a campaign or with an end before its start', function (string $campaign, int $months) {
    $this->service->grantGift(User::factory()->create(), now(), now()->addMonthsNoOverflow($months), $campaign);
})->with([
    'blank campaign' => [' ', 1],
    'ends at its start' => ['x', 0],
])->throws(InvalidArgumentException::class);

it('records a purchase as one paid period', function () {
    $user = User::factory()->create();

    $grant = $this->service->recordPurchase($user, 'paddle', 'txn_1', 'sub_1', now(), now()->addMonthNoOverflow());

    expect($grant->source)->toBe(PremiumGrantSource::Purchase)
        ->and($grant->provider)->toBe('paddle')
        ->and($grant->provider_reference)->toBe('txn_1')
        ->and($grant->provider_subscription_id)->toBe('sub_1')
        ->and($grant->campaign)->toBeNull()
        ->and($user->hasPremium())->toBeTrue();
});

it('records a repeated purchase webhook once and leaves the row unchanged', function () {
    $user = User::factory()->create();

    $first = $this->service->recordPurchase($user, 'paddle', 'txn_1', 'sub_1', now(), now()->addMonthNoOverflow());
    $again = $this->service->recordPurchase($user, 'paddle', 'txn_1', 'sub_1', now()->addDay(), now()->addMonthsNoOverflow(2));

    expect(PremiumGrant::count())->toBe(1)
        ->and($again->id)->toBe($first->id)
        ->and($again->ends_at->equalTo($first->ends_at))->toBeTrue();
});

it('keeps the same reference from two providers apart', function () {
    $user = User::factory()->create();

    $this->service->recordPurchase($user, 'paddle', 'ref_1', null, now(), now()->addMonthNoOverflow());
    $this->service->recordPurchase($user, 'other', 'ref_1', null, now(), now()->addMonthNoOverflow());

    expect(PremiumGrant::count())->toBe(2);
});

it('revokes one paid period on a refund and keeps the previous one', function () {
    $user = User::factory()->create();
    $previous = $this->service->recordPurchase($user, 'paddle', 'txn_oct', 'sub_1', now()->subMonthNoOverflow(), now()->addDay());
    $current = $this->service->recordPurchase($user, 'paddle', 'txn_nov', 'sub_1', now()->addDay(), now()->addMonthNoOverflow()->addDay());

    expect($this->service->revokePurchase('paddle', 'txn_nov', 'refund'))->toBeTrue();

    expect($current->fresh()->revoked_at)->not->toBeNull()
        ->and($current->fresh()->revoke_reason)->toBe('refund')
        ->and($previous->fresh()->revoked_at)->toBeNull()
        ->and($user->hasPremium())->toBeTrue();
});

it('answers false for a refund of an unknown payment', function () {
    expect($this->service->revokePurchase('paddle', 'txn_unknown', 'refund'))->toBeFalse();
});

it('finds a paid period left on a subscription while an unrevoked purchase from it has not ended', function () {
    $user = User::factory()->create();
    $this->service->recordPurchase($user, 'paddle', 'txn_oct', 'sub_1', now()->subMonthNoOverflow(), now()->addDay());

    expect($this->service->paidPeriodRemains('paddle', 'sub_1'))->toBeTrue();
});

it('counts a paid period that starts later', function () {
    $user = User::factory()->create();
    $this->service->recordPurchase($user, 'paddle', 'txn_dec', 'sub_1', now()->addDay(), now()->addMonthNoOverflow());

    expect($this->service->paidPeriodRemains('paddle', 'sub_1'))->toBeTrue();
});

it('finds no paid period left once the only current one is revoked, whatever else the user holds', function () {
    $user = User::factory()->create();
    $this->service->recordPurchase($user, 'paddle', 'txn_sep', 'sub_1', now()->subMonthsNoOverflow(2), now()->subMonthNoOverflow());
    $this->service->recordPurchase($user, 'paddle', 'txn_nov', 'sub_1', now()->subDay(), now()->addMonthNoOverflow());
    $this->service->recordPurchase($user, 'paddle', 'txn_other', 'sub_2', now()->subDay(), now()->addMonthNoOverflow());
    $this->service->grantGift($user, now()->subDay(), now()->addYear(), 'launch-2026');

    $this->service->revokePurchase('paddle', 'txn_nov', 'refund');

    expect($this->service->paidPeriodRemains('paddle', 'sub_1'))->toBeFalse()
        ->and($this->service->paidPeriodRemains('paddle', 'sub_2'))->toBeTrue()
        ->and($this->service->paidPeriodRemains('other', 'sub_2'))->toBeFalse();
});

it('ends premium when the only grant is revoked', function () {
    $user = User::factory()->create();
    $grant = $this->service->grantGift($user, now(), now()->addMonthNoOverflow(), 'x');

    $this->service->revoke($grant, 'Mistake');

    expect($user->hasPremium())->toBeFalse()
        ->and($grant->fresh()->revoke_reason)->toBe('Mistake');
});

it('keeps the first reason and time when a grant is revoked twice', function () {
    $grant = PremiumGrant::factory()->create();
    $this->service->revoke($grant, 'first');
    $revokedAt = $grant->fresh()->revoked_at;

    Carbon::setTestNow(now()->addHour());
    $this->service->revoke($grant->fresh(), 'second');

    expect($grant->fresh()->revoke_reason)->toBe('first')
        ->and($grant->fresh()->revoked_at->equalTo($revokedAt))->toBeTrue();
});

it('has no current end without premium', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->expired()->create();
    PremiumGrant::factory()->for($user)->create(['starts_at' => now()->addDay(), 'ends_at' => now()->addMonth()]);

    expect($this->service->currentEnd($user))->toBeNull();
});

it('gives the latest end among overlapping grants with its source', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->create(['starts_at' => now()->subYear(), 'ends_at' => now()->addMonths(2)]);
    PremiumGrant::factory()->for($user)->purchase()->create(['starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()]);

    $end = $this->service->currentEnd($user);

    expect($end['ends_at']->equalTo(now()->addMonths(2)))->toBeTrue()
        ->and($end['source'])->toBe(PremiumGrantSource::Gift);
});

it('follows a grant that starts when the current one ends', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->create(['starts_at' => now()->subMonth(), 'ends_at' => now()->addMonth()]);
    PremiumGrant::factory()->for($user)->purchase()->create(['starts_at' => now()->addMonth(), 'ends_at' => now()->addMonths(2)]);
    PremiumGrant::factory()->for($user)->create(['starts_at' => now()->addMonths(3), 'ends_at' => now()->addMonths(4)]);

    $end = $this->service->currentEnd($user);

    expect($end['ends_at']->equalTo(now()->addMonths(2)))->toBeTrue()
        ->and($end['source'])->toBe(PremiumGrantSource::Purchase);
});

it('has no end date when a grant without an end is in the chain', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->create(['starts_at' => now()->subMonth(), 'ends_at' => now()->addMonth()]);
    PremiumGrant::factory()->for($user)->lifetime()->create(['starts_at' => now()->addWeek()]);

    expect($this->service->currentEnd($user))->toBe(['ends_at' => null, 'source' => PremiumGrantSource::Gift]);
});

it('skips revoked grants when working out the end', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->create(['starts_at' => now()->subMonth(), 'ends_at' => now()->addMonth()]);
    PremiumGrant::factory()->for($user)->lifetime()->revoked()->create();

    expect($this->service->currentEnd($user)['ends_at']->equalTo(now()->addMonth()))->toBeTrue();
});

it('stores a UTC time from a webhook as the same moment', function () {
    $user = User::factory()->create();
    $endsAt = Carbon::parse('2026-12-03 12:00:00', 'UTC');

    $grant = $this->service->recordPurchase($user, 'paddle', 'txn_utc', null, now(), $endsAt);

    expect($grant->fresh()->ends_at->equalTo($endsAt))->toBeTrue();
});

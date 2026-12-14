<?php

use App\Enums\PremiumStanding;
use App\Models\PremiumGrant;
use App\Models\PremiumSubscription;
use App\Models\User;
use App\Services\PremiumStandingService;
use Carbon\Carbon;

/*
 * PremiumStandingService (#985): where a user stands with Premium, from Akluma's own
 * tables. A running subscription decides first; without one, the grants do.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00', 'UTC'));
    $this->service = app(PremiumStandingService::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('is None with no Premium and no subscription', function () {
    expect($this->service->for(User::factory()->create())['standing'])->toBe(PremiumStanding::None);
});

it('is Gift with the gift end date', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->gift()->for($user)->create(['ends_at' => '2027-11-04 12:00:00']);

    $standing = $this->service->for($user);

    expect($standing['standing'])->toBe(PremiumStanding::Gift)
        ->and($standing['date']->toDateString())->toBe('2027-11-04');
});

it('is GiftNoEnd for a gift with no end date', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->gift()->lifetime()->for($user)->create();

    expect($this->service->for($user)['standing'])->toBe(PremiumStanding::GiftNoEnd);
});

it('is PaidUntil for a paid period with no running subscription', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->purchase()->for($user)->create(['ends_at' => '2026-12-04 12:00:00']);
    PremiumSubscription::factory()->canceled()->for($user)->create();

    $standing = $this->service->for($user);

    expect($standing['standing'])->toBe(PremiumStanding::PaidUntil)
        ->and($standing['date']->toDateString())->toBe('2026-12-04');
});

it('follows the grant that ends last', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->purchase()->for($user)->create(['ends_at' => '2026-12-04 12:00:00']);
    PremiumGrant::factory()->gift()->for($user)->create(['ends_at' => '2027-11-04 12:00:00']);

    expect($this->service->for($user)['standing'])->toBe(PremiumStanding::Gift);
});

it('is Renewing with the next billing date, even while a gift runs', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->gift()->for($user)->create(['ends_at' => '2027-11-04 12:00:00']);
    PremiumSubscription::factory()->for($user)->create(['next_billed_at' => '2026-12-04 12:00:00']);

    $standing = $this->service->for($user);

    expect($standing['standing'])->toBe(PremiumStanding::Renewing)
        ->and($standing['date']->toDateString())->toBe('2026-12-04')
        ->and($standing['subscription'])->not->toBeNull();
});

it('is Cancelling with the end and the day it was cancelled', function () {
    $user = User::factory()->create();
    PremiumSubscription::factory()->cancelling()->for($user)->create([
        'scheduled_cancel_at' => '2026-12-04 12:00:00',
        'cancel_requested_at' => '2026-11-03 09:00:00',
    ]);

    $standing = $this->service->for($user);

    expect($standing['standing'])->toBe(PremiumStanding::Cancelling)
        ->and($standing['date']->toDateString())->toBe('2026-12-04')
        ->and($standing['cancelled_at']->toDateString())->toBe('2026-11-03');
});

it('is PastDue with the day the payment first failed', function () {
    $user = User::factory()->create();
    PremiumSubscription::factory()->pastDue()->for($user)->create(['past_due_since' => '2026-11-01 12:05:00']);

    $standing = $this->service->for($user);

    expect($standing['standing'])->toBe(PremiumStanding::PastDue)
        ->and($standing['date']->toDateString())->toBe('2026-11-01');
});

it('is Paused for a paused subscription', function () {
    $user = User::factory()->create();
    PremiumSubscription::factory()->paused()->for($user)->create();

    expect($this->service->for($user)['standing'])->toBe(PremiumStanding::Paused);
});

it('lets only people without a running subscription or an endless gift buy', function () {
    expect(collect(PremiumStanding::cases())->filter->canBuy()->values()->all())
        ->toBe([PremiumStanding::None, PremiumStanding::Gift, PremiumStanding::PaidUntil]);
});

it('allows Undo only while the cancellation is more than 30 minutes away', function (string $endsAt, bool $canUndo) {
    $user = User::factory()->create();
    PremiumSubscription::factory()->cancelling()->for($user)->create(['scheduled_cancel_at' => $endsAt]);

    $standing = $this->service->for($user);

    expect($standing['standing'])->toBe(PremiumStanding::Cancelling)
        ->and($standing['can_undo'])->toBe($canUndo);
})->with([
    'a month away' => ['2026-12-04 12:00:00', true],
    '31 minutes away' => ['2026-11-04 12:31:00', true],
    '30 minutes away' => ['2026-11-04 12:30:00', false],
    '5 minutes away' => ['2026-11-04 12:05:00', false],
]);

it('treats a cancellation whose date has passed as ended, before Paddle says so', function () {
    $user = User::factory()->create();
    PremiumSubscription::factory()->cancelling()->for($user)->create(['scheduled_cancel_at' => '2026-11-04 11:59:00']);

    expect($this->service->for($user)['standing'])->toBe(PremiumStanding::None);

    PremiumGrant::factory()->purchase()->for($user)->create(['ends_at' => '2026-11-04 12:10:00']);

    expect($this->service->for($user)['standing'])->toBe(PremiumStanding::PaidUntil);
});

it('never offers Undo outside a cancellation', function () {
    $user = User::factory()->create();
    PremiumSubscription::factory()->for($user)->create();

    expect($this->service->for($user)['can_undo'])->toBeFalse();
});

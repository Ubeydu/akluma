<?php

use App\Enums\PremiumGrantSource;
use App\Models\PremiumGrant;
use App\Models\User;
use Carbon\Carbon;

/*
 * Who has Premium (#984): User::hasPremium() is true while any grant is open, and reads
 * only the premium_grants table.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-03 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('has no premium without a grant', function () {
    expect(User::factory()->create()->hasPremium())->toBeFalse();
});

it('has premium with an active grant', function (string $state) {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->{$state}()->create();

    expect($user->hasPremium())->toBeTrue();
})->with(['gift', 'purchase', 'lifetime']);

it('has no premium with only an expired or revoked grant', function (string $state) {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->{$state}()->create();

    expect($user->hasPremium())->toBeFalse();
})->with(['expired', 'revoked']);

it('has no premium before a grant starts', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->create([
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addMonth(),
    ]);

    expect($user->hasPremium())->toBeFalse();

    Carbon::setTestNow(now()->addDays(2));

    expect($user->hasPremium())->toBeTrue();
});

it('ends premium at the exact end time', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->create([
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMinute(),
    ]);

    expect($user->hasPremium())->toBeTrue();

    Carbon::setTestNow(now()->addMinute());

    expect($user->hasPremium())->toBeFalse();
});

it('keeps premium while any overlapping window is open', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->create([
        'starts_at' => now()->subMonths(11),
        'ends_at' => now()->addMonth(),
    ]);
    PremiumGrant::factory()->for($user)->purchase()->create([
        'starts_at' => now()->subDays(5),
        'ends_at' => now()->addMonths(3),
    ]);

    Carbon::setTestNow(now()->addMonths(2));

    expect($user->hasPremium())->toBeTrue();

    Carbon::setTestNow(now()->addMonths(2));

    expect($user->hasPremium())->toBeFalse();
});

it('ignores another user\'s grant', function () {
    $user = User::factory()->create();
    User::factory()->withPremium()->create();

    expect($user->hasPremium())->toBeFalse();
});

it('gives the withPremium factory state an active gift', function () {
    $user = User::factory()->withPremium()->create();

    expect($user->hasPremium())->toBeTrue()
        ->and($user->premiumGrants()->sole()->source)->toBe(PremiumGrantSource::Gift);
});

it('deletes a user\'s grants with the account and keeps the grants they gave', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $given = PremiumGrant::factory()->for($user)->create(['granted_by' => $admin->id]);
    $own = PremiumGrant::factory()->for($admin)->create();

    $admin->delete();

    expect(PremiumGrant::find($own->id))->toBeNull()
        ->and($given->fresh())->not->toBeNull()
        ->and($given->fresh()->granted_by)->toBeNull();
});

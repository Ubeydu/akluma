<?php

use App\Models\PiggyBank;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

/*
 * The data shape of shared piggy banks (#576): members in piggy_bank_members, the owner
 * kept apart as piggy_banks.user_id, and shared_at set once and never cleared.
 */

it('is not shared and has no members until someone joins', function () {
    $piggyBank = PiggyBank::factory()->classic()->create();

    expect($piggyBank->isShared())->toBeFalse()
        ->and($piggyBank->members)->toBeEmpty()
        ->and(PiggyBank::notShared()->whereKey($piggyBank->id)->exists())->toBeTrue();
});

it('lists its members with their join dates, and each member sees it among their shared piggy banks', function () {
    $owner = User::factory()->create();
    [$first, $second] = User::factory()->count(2)->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($first, $second)->create();

    $members = $piggyBank->members()->orderBy('piggy_bank_members.joined_at')->get();

    expect($piggyBank->isShared())->toBeTrue()
        ->and($members->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and($members[0]->pivot->joined_at)->not->toBeNull()
        ->and($piggyBank->hasMember($first))->toBeTrue()
        ->and($piggyBank->hasMember($owner))->toBeFalse()
        ->and($first->sharedPiggyBanks->pluck('id')->all())->toBe([$piggyBank->id])
        ->and($owner->sharedPiggyBanks)->toBeEmpty()
        ->and(PiggyBank::notShared()->whereKey($piggyBank->id)->exists())->toBeFalse();
});

it('stays shared after every member has left', function () {
    $member = User::factory()->create();
    $piggyBank = PiggyBank::factory()->classic()->sharedWith($member)->create();

    $piggyBank->members()->detach($member->id);

    expect($piggyBank->fresh()->isShared())->toBeTrue()
        ->and($piggyBank->fresh()->members)->toBeEmpty();
});

it('refuses the same member twice', function () {
    $member = User::factory()->create();
    $piggyBank = PiggyBank::factory()->classic()->sharedWith($member)->create();

    $piggyBank->members()->attach($member->id, ['joined_at' => now()]);
})->throws(UniqueConstraintViolationException::class);

it('drops a member row when that member deletes their account', function () {
    $member = User::factory()->create();
    $piggyBank = PiggyBank::factory()->classic()->sharedWith($member)->create();

    $member->delete();

    expect($piggyBank->fresh()->members)->toBeEmpty()
        ->and($piggyBank->fresh()->isShared())->toBeTrue();
});

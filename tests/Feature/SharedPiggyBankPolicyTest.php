<?php

use App\Models\PiggyBank;
use App\Models\User;
use App\Models\Vault;

/*
 * Who may do what with a shared piggy bank (#576). view: owner and members. contribute
 * (money moves, name, details, target): owner, and members while the piggy bank is active.
 * update stays owner only. share (create an invite link): the owner of an active classic
 * piggy bank with no vault and room for another member. delete (#839): the owner only, in
 * every status.
 */

function policyTestSetup(string $status = 'active'): array
{
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $stranger = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['status' => $status]);

    return [$owner, $member, $stranger, $piggyBank];
}

it('lets the owner and members view, and nobody else', function () {
    [$owner, $member, $stranger, $piggyBank] = policyTestSetup();

    expect($owner->can('view', $piggyBank))->toBeTrue()
        ->and($member->can('view', $piggyBank))->toBeTrue()
        ->and($stranger->can('view', $piggyBank))->toBeFalse();
});

it('keeps update for the owner only', function () {
    [$owner, $member, $stranger, $piggyBank] = policyTestSetup();

    expect($owner->can('update', $piggyBank))->toBeTrue()
        ->and($member->can('update', $piggyBank))->toBeFalse()
        ->and($stranger->can('update', $piggyBank))->toBeFalse();
});

it('lets the owner delete in every status, shared or not', function (Closure $makePiggyBank) {
    $owner = User::factory()->create();
    $piggyBank = $makePiggyBank($owner);

    expect($piggyBank)->toBeInstanceOf(PiggyBank::class);

    expect($owner->can('delete', $piggyBank))->toBeTrue();
})->with([
    'scheduled active' => fn (User $owner) => PiggyBank::factory()->for($owner)->create(['status' => 'active']),
    'scheduled paused' => fn (User $owner) => PiggyBank::factory()->for($owner)->create(['status' => 'paused']),
    'scheduled done' => fn (User $owner) => PiggyBank::factory()->for($owner)->create(['status' => 'done']),
    'scheduled cancelled' => fn (User $owner) => PiggyBank::factory()->for($owner)->create(['status' => 'cancelled']),
    'classic active' => fn (User $owner) => PiggyBank::factory()->for($owner)->classic()->create(['status' => 'active']),
    'classic done' => fn (User $owner) => PiggyBank::factory()->for($owner)->classic()->create(['status' => 'done']),
    'classic cancelled' => fn (User $owner) => PiggyBank::factory()->for($owner)->classic()->create(['status' => 'cancelled']),
    'shared active' => fn (User $owner) => PiggyBank::factory()->for($owner)->classic()->sharedWith(User::factory()->create())->create(),
    'shared cancelled' => fn (User $owner) => PiggyBank::factory()->for($owner)->classic()->sharedWith(User::factory()->create())->create(['status' => 'cancelled']),
]);

it('refuses the delete to a member and to a stranger in every status', function (string $status) {
    [, $member, $stranger, $piggyBank] = policyTestSetup($status);

    expect($member->can('delete', $piggyBank))->toBeFalse()
        ->and($stranger->can('delete', $piggyBank))->toBeFalse();
})->with(['active', 'done', 'cancelled']);

it('lets members contribute only while the piggy bank is active', function (string $status, bool $memberCan) {
    [$owner, $member, $stranger, $piggyBank] = policyTestSetup($status);

    expect($owner->can('contribute', $piggyBank))->toBeTrue()
        ->and($member->can('contribute', $piggyBank))->toBe($memberCan)
        ->and($stranger->can('contribute', $piggyBank))->toBeFalse();
})->with([
    'active' => ['active', true],
    'done' => ['done', false],
    'cancelled' => ['cancelled', false],
]);

it('lets the owner share an active classic piggy bank with no vault', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    expect($owner->can('share', $piggyBank))->toBeTrue();
});

it('refuses sharing to a member and to a stranger', function () {
    [, $member, $stranger, $piggyBank] = policyTestSetup();

    expect($member->can('share', $piggyBank))->toBeFalse()
        ->and($stranger->can('share', $piggyBank))->toBeFalse();
});

it('refuses sharing a scheduled, done, cancelled or vaulted piggy bank', function (Closure $makePiggyBank) {
    $owner = User::factory()->create();
    $piggyBank = $makePiggyBank($owner);

    expect($piggyBank)->toBeInstanceOf(PiggyBank::class);

    expect($owner->can('share', $piggyBank))->toBeFalse();
})->with([
    'scheduled' => fn (User $owner) => PiggyBank::factory()->for($owner)->create(),
    'done' => fn (User $owner) => PiggyBank::factory()->for($owner)->classic()->create(['status' => 'done']),
    'cancelled' => fn (User $owner) => PiggyBank::factory()->for($owner)->classic()->create(['status' => 'cancelled']),
    'in a vault' => fn (User $owner) => PiggyBank::factory()->for($owner)->classic()->create([
        'vault_id' => Vault::factory()->for($owner)->create()->id,
    ]),
]);

it('refuses sharing once the piggy bank has the most members it can hold', function () {
    $owner = User::factory()->create();
    $members = User::factory()->count(PiggyBank::MAX_MEMBERS)->create();
    $full = PiggyBank::factory()->for($owner)->classic()->sharedWith(...$members->all())->create();

    $oneShort = PiggyBank::factory()->for($owner)->classic()
        ->sharedWith(...$members->take(PiggyBank::MAX_MEMBERS - 1)->all())->create();

    expect($owner->can('share', $full))->toBeFalse()
        ->and($owner->can('share', $oneShort))->toBeTrue();
});

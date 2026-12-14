<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankInvite;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

/*
 * Invite links (#576). The owner creates one, optionally labelled, and can cancel it. The
 * token is found by its SHA-256 and kept encrypted only so the owner can copy a pending
 * link again; cancelling wipes that copy, and the daily prune deletes expired links.
 */

function inviteTestOwnerBank(): array
{
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    return [$owner, $piggyBank];
}

it('creates a 7-day link with a label, stores its hash and an encrypted copy of the token', function () {
    [$owner, $piggyBank] = inviteTestOwnerBank();

    actingAs($owner)
        ->post("/en/piggy-banks/$piggyBank->id/invites", ['label' => 'Mum'])
        ->assertRedirect("/en/piggy-banks/$piggyBank->id#sharing")
        ->assertSessionHas('new_invite_id')
        ->assertSessionHas('success');

    $invite = PiggyBankInvite::sole();
    $token = $invite->token_encrypted;
    $raw = DB::table('piggy_bank_invites')->where('id', $invite->id)->value('token_encrypted');

    expect($invite->piggy_bank_id)->toBe($piggyBank->id)
        ->and($invite->created_by_user_id)->toBe($owner->id)
        ->and($invite->label)->toBe('Mum')
        ->and($token)->toMatch('/^[A-Za-z0-9]{22}$/')
        ->and($invite->token_hash)->toBe(hash('sha256', $token))
        ->and($raw)->not->toContain($token)
        ->and($invite->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()))->toBeTrue()
        ->and(session('new_invite_id'))->toBe($invite->id);
});

it('creates a link without a label', function () {
    [$owner, $piggyBank] = inviteTestOwnerBank();

    actingAs($owner)->post("/en/piggy-banks/$piggyBank->id/invites")->assertSessionHasNoErrors();

    expect(PiggyBankInvite::sole()->label)->toBeNull();
});

it('refuses a label longer than 50 characters', function () {
    [$owner, $piggyBank] = inviteTestOwnerBank();

    actingAs($owner)
        ->post("/en/piggy-banks/$piggyBank->id/invites", ['label' => str_repeat('a', 51)])
        ->assertSessionHasErrors('label');

    expect(PiggyBankInvite::count())->toBe(0);
});

it('gives every link its own token', function () {
    [$owner, $piggyBank] = inviteTestOwnerBank();

    actingAs($owner)->post("/en/piggy-banks/$piggyBank->id/invites");
    actingAs($owner)->post("/en/piggy-banks/$piggyBank->id/invites");

    expect(PiggyBankInvite::pluck('token_hash')->unique())->toHaveCount(2);
});

it('refuses a member and a stranger', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $stranger = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create();

    actingAs($member)->post("/en/piggy-banks/$piggyBank->id/invites")->assertForbidden();
    actingAs($stranger)->post("/en/piggy-banks/$piggyBank->id/invites")->assertForbidden();

    expect(PiggyBankInvite::count())->toBe(0);
});

it('refuses a scheduled, done, cancelled or vaulted piggy bank', function (Closure $makePiggyBank) {
    $owner = User::factory()->create();
    $piggyBank = $makePiggyBank($owner);

    expect($piggyBank)->toBeInstanceOf(PiggyBank::class);

    actingAs($owner)->post("/en/piggy-banks/$piggyBank->id/invites")->assertForbidden();

    expect(PiggyBankInvite::count())->toBe(0);
})->with([
    'scheduled' => fn (User $owner) => PiggyBank::factory()->for($owner)->create(),
    'done' => fn (User $owner) => PiggyBank::factory()->for($owner)->classic()->create(['status' => 'done']),
    'cancelled' => fn (User $owner) => PiggyBank::factory()->for($owner)->classic()->create(['status' => 'cancelled']),
    'in a vault' => fn (User $owner) => PiggyBank::factory()->for($owner)->classic()->create([
        'vault_id' => Vault::factory()->for($owner)->create()->id,
    ]),
]);

it('refuses a new link once members and pending links fill every place', function () {
    $owner = User::factory()->create();
    $members = User::factory()->count(3)->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith(...$members->all())->create();
    PiggyBankInvite::factory()->count(2)->for($piggyBank)->create();

    actingAs($owner)
        ->post("/en/piggy-banks/$piggyBank->id/invites")
        ->assertRedirect("/en/piggy-banks/$piggyBank->id#sharing")
        ->assertSessionHas('error');

    expect($piggyBank->invites()->count())->toBe(2);
});

it('does not count cancelled or expired links against the places', function () {
    $owner = User::factory()->create();
    $members = User::factory()->count(3)->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith(...$members->all())->create();
    PiggyBankInvite::factory()->for($piggyBank)->revoked()->create();
    PiggyBankInvite::factory()->for($piggyBank)->expired()->create();
    PiggyBankInvite::factory()->for($piggyBank)->create();

    actingAs($owner)
        ->post("/en/piggy-banks/$piggyBank->id/invites")
        ->assertSessionHas('new_invite_id');

    expect($piggyBank->invites()->pending()->count())->toBe(2);
});

it('cancels a pending link and wipes the copy of its token', function () {
    [$owner, $piggyBank] = inviteTestOwnerBank();
    $invite = PiggyBankInvite::factory()->for($piggyBank)->create();

    actingAs($owner)
        ->delete("/en/piggy-banks/$piggyBank->id/invites/$invite->id")
        ->assertRedirect("/en/piggy-banks/$piggyBank->id#sharing")
        ->assertSessionHas('success');

    $invite->refresh();

    expect($invite->revoked_at)->not->toBeNull()
        ->and($invite->token_encrypted)->toBeNull()
        ->and($piggyBank->invites()->pending()->count())->toBe(0);
});

it('refuses a member or a stranger cancelling a link', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $stranger = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create();
    $invite = PiggyBankInvite::factory()->for($piggyBank)->create();

    actingAs($member)->delete("/en/piggy-banks/$piggyBank->id/invites/$invite->id")->assertForbidden();
    actingAs($stranger)->delete("/en/piggy-banks/$piggyBank->id/invites/$invite->id")->assertForbidden();

    expect($invite->fresh()->revoked_at)->toBeNull();
});

it('will not cancel another piggy bank\'s link or one that is no longer pending', function () {
    [$owner, $piggyBank] = inviteTestOwnerBank();
    $otherInvite = PiggyBankInvite::factory()->create();
    $expired = PiggyBankInvite::factory()->for($piggyBank)->expired()->create();

    actingAs($owner)->delete("/en/piggy-banks/$piggyBank->id/invites/$otherInvite->id")->assertNotFound();
    actingAs($owner)->delete("/en/piggy-banks/$piggyBank->id/invites/$expired->id")->assertNotFound();

    expect($otherInvite->fresh()->revoked_at)->toBeNull();
});

it('prunes expired links and keeps pending ones', function () {
    $pending = PiggyBankInvite::factory()->create();
    $expired = PiggyBankInvite::factory()->expired()->create();

    Artisan::call('model:prune', ['--model' => [PiggyBankInvite::class]]);

    expect(PiggyBankInvite::find($pending->id))->not->toBeNull()
        ->and(PiggyBankInvite::find($expired->id))->toBeNull();
});

<?php

use App\Enums\PiggyBankEventType;
use App\Models\PiggyBank;
use App\Models\PiggyBankEvent;
use App\Models\PiggyBankInvite;
use App\Models\PiggyBankTransaction;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * Leaving, removing and the ownership handover (#576). When the owner leaves, or deletes
 * their account from the profile page or the admin panel, each of their piggy banks with
 * members passes to the member who joined first. The reminder is switched off, pending
 * links are cancelled, the event keeps the old owner's name, and nobody's money moves.
 */

beforeEach(fn () => app()->setLocale('en'));

/**
 * An owner with 300 in, Can (joined first) with 200 in and Elif (joined second).
 *
 * @return array{0: User, 1: User, 2: User, 3: PiggyBank}
 */
function handoverTestSetup(): array
{
    $owner = User::factory()->create(['name' => 'Ayşe Demir']);
    $can = User::factory()->create(['name' => 'Can Yılmaz']);
    $elif = User::factory()->create(['name' => 'Elif Kaya']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->withClassicReminder()
        ->sharedWith($can, $elif)->create(['name' => 'Rome trip']);

    foreach ([[$owner, 300], [$can, 200]] as [$saver, $amount]) {
        PiggyBankTransaction::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'user_id' => $saver->id,
            'type' => 'manual_add',
            'amount' => $amount,
        ]);
    }

    return [$owner, $can, $elif, $piggyBank];
}

// ──────────────────────────────────────────────────
// The owner leaves
// ──────────────────────────────────────────────────

it('passes the piggy bank to the member who joined first when the owner leaves', function () {
    [$owner, $can, $elif, $piggyBank] = handoverTestSetup();
    $pending = PiggyBankInvite::factory()->for($piggyBank)->create();

    actingAs($owner)->post("/en/piggy-banks/$piggyBank->id/leave")
        ->assertRedirect(localizedRoute('localized.piggy-banks.index'))
        ->assertSessionHas('success')
        ->assertSessionHas('success_duration', 7000);

    $piggyBank->refresh();
    $event = PiggyBankEvent::where('piggy_bank_id', $piggyBank->id)
        ->where('event_type', PiggyBankEventType::OwnershipTransferred)->sole();

    expect($piggyBank->user_id)->toBe($can->id)
        ->and($piggyBank->hasMember($can))->toBeFalse()
        ->and($piggyBank->hasMember($elif))->toBeTrue()
        ->and($piggyBank->hasMember($owner))->toBeFalse()
        ->and($piggyBank->classic_reminder_enabled)->toBeFalse()
        ->and($piggyBank->isShared())->toBeTrue()
        ->and($pending->fresh()->revoked_at)->not->toBeNull()
        ->and($event->old_values)->toEqual(['owner_user_id' => $owner->id])
        ->and($event->new_values)->toEqual(['owner_user_id' => $can->id])
        ->and($event->context)->toEqual(['reason' => 'left', 'previous_owner_name' => 'Ayşe Demir'])
        ->and($piggyBank->balance)->toEqual(500)
        ->and($piggyBank->transactions()->where('user_id', $owner->id)->sum('amount'))->toEqual(300);
});

it('chooses by join date, then by the earliest member row on a tie', function () {
    $owner = User::factory()->create();
    [$later, $tiedFirst, $tiedSecond] = User::factory()->count(3)->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create(['shared_at' => now()]);
    $piggyBank->members()->attach($later->id, ['joined_at' => now()->subDay()]);
    $piggyBank->members()->attach($tiedFirst->id, ['joined_at' => now()->subDays(3)]);
    $piggyBank->members()->attach($tiedSecond->id, ['joined_at' => now()->subDays(3)]);

    actingAs($owner)->post("/en/piggy-banks/$piggyBank->id/leave");

    expect($piggyBank->fresh()->user_id)->toBe($tiedFirst->id);
});

it('will not let an owner leave a piggy bank nobody else is in', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    actingAs($owner)->post("/en/piggy-banks/$piggyBank->id/leave")
        ->assertRedirect("/en/piggy-banks/$piggyBank->id#sharing")
        ->assertSessionHas('error');

    expect($piggyBank->fresh()->user_id)->toBe($owner->id)
        ->and(PiggyBankEvent::where('event_type', PiggyBankEventType::OwnershipTransferred)->count())->toBe(0);
});

it('keeps the shared piggy bank on the new owner\'s index and off the old owner\'s', function () {
    [$owner, $can, , $piggyBank] = handoverTestSetup();

    actingAs($owner)->post("/en/piggy-banks/$piggyBank->id/leave");

    actingAs($can)->get('/en/piggy-banks')->assertSee('Rome trip');
    actingAs($owner)->get('/en/piggy-banks')->assertDontSee('Rome trip');
    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertForbidden();
});

// ──────────────────────────────────────────────────
// The owner deletes their account
// ──────────────────────────────────────────────────

it('hands over and keeps the old owner\'s money as a deleted account when the owner deletes their account', function (string $path) {
    [$owner, $can, , $piggyBank] = handoverTestSetup();
    $ownRow = PiggyBankTransaction::where('piggy_bank_id', $piggyBank->id)->where('user_id', $owner->id)->sole();
    $unsharedPiggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    if ($path === 'profile') {
        actingAs($owner)->delete('/en/profile', ['password' => 'password'])->assertSessionHasNoErrors();
    } else {
        actingAs(User::factory()->admin()->create())->delete("/admin/users/$owner->id")->assertRedirect();
    }

    $piggyBank->refresh();
    $event = PiggyBankEvent::where('piggy_bank_id', $piggyBank->id)
        ->where('event_type', PiggyBankEventType::OwnershipTransferred)->sole();

    expect(User::find($owner->id))->toBeNull()
        ->and($piggyBank->user_id)->toBe($can->id)
        ->and($piggyBank->classic_reminder_enabled)->toBeFalse()
        ->and($ownRow->fresh()->user_id)->toBeNull()
        ->and($piggyBank->balance)->toEqual(500)
        ->and($event->context)->toEqual(['reason' => 'account_deleted', 'previous_owner_name' => 'Ayşe Demir'])
        ->and(PiggyBank::find($unsharedPiggyBank->id))->toBeNull();
})->with(['profile', 'admin']);

it('logs a member\'s leaving when the member deletes their account', function () {
    [, , $elif, $piggyBank] = handoverTestSetup();

    actingAs($elif)->delete('/en/profile', ['password' => 'password'])->assertSessionHasNoErrors();

    $event = PiggyBankEvent::where('piggy_bank_id', $piggyBank->id)->where('event_type', PiggyBankEventType::MemberLeft)->sole();

    expect($piggyBank->fresh()->hasMember($elif))->toBeFalse()
        ->and($event->context)->toEqual(['reason' => 'account_deleted', 'member_name' => 'Elif Kaya']);
});

// ──────────────────────────────────────────────────
// A member leaves, the owner removes a member
// ──────────────────────────────────────────────────

it('lets a member leave and keeps their money under their name', function () {
    [, $can, , $piggyBank] = handoverTestSetup();

    actingAs($can)->post("/en/piggy-banks/$piggyBank->id/leave")
        ->assertRedirect(localizedRoute('localized.piggy-banks.index'))
        ->assertSessionHas('success')
        ->assertSessionHas('success_duration', 7000);

    expect($piggyBank->fresh()->hasMember($can))->toBeFalse()
        ->and($piggyBank->transactions()->where('user_id', $can->id)->sum('amount'))->toEqual(200)
        ->and(PiggyBankEvent::where('event_type', PiggyBankEventType::MemberLeft)->sole()->actor_user_id)->toBe($can->id);
});

it('refuses Leave to someone who is not in the piggy bank', function () {
    [, , , $piggyBank] = handoverTestSetup();

    actingAs(User::factory()->create())->post("/en/piggy-banks/$piggyBank->id/leave")->assertForbidden();
});

it('lets the owner remove a member and keeps their money', function () {
    [$owner, $can, , $piggyBank] = handoverTestSetup();

    actingAs($owner)->delete("/en/piggy-banks/$piggyBank->id/members/$can->id")
        ->assertRedirect("/en/piggy-banks/$piggyBank->id#sharing")
        ->assertSessionHas('success');

    expect($piggyBank->fresh()->hasMember($can))->toBeFalse()
        ->and($piggyBank->balance)->toEqual(500)
        ->and(PiggyBankEvent::where('event_type', PiggyBankEventType::MemberRemoved)->sole()->new_values)->toEqual(['member_user_id' => $can->id]);
});

it('refuses Remove to a member and to a stranger, and 404s for someone who is not a member', function () {
    [$owner, $can, $elif, $piggyBank] = handoverTestSetup();

    actingAs($can)->delete("/en/piggy-banks/$piggyBank->id/members/$elif->id")->assertForbidden();
    actingAs(User::factory()->create())->delete("/en/piggy-banks/$piggyBank->id/members/$elif->id")->assertForbidden();
    actingAs($owner)->delete("/en/piggy-banks/$piggyBank->id/members/".User::factory()->create()->id)->assertNotFound();

    expect($piggyBank->fresh()->members)->toHaveCount(2);
});

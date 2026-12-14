<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankInvite;
use App\Models\PremiumGrant;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * Inviting people once the paid plan launches (#951): an owner without premium sees why
 * instead of the Invite button and is refused with the same message, while a link made
 * before launch still lets someone join for free. These owners hold no Premium grant (#984).
 */

beforeEach(function () {
    app()->setLocale('en');
    config()->set('features.premium_enforced', true);
});

function inviteLockOwnerBank(): array
{
    $owner = User::factory()->create(['language' => 'en']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    return [$owner, $piggyBank];
}

it('shows an owner without premium why they cannot invite instead of the Invite button', function () {
    [$owner, $piggyBank] = inviteLockOwnerBank();

    $html = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

    expect($html)->toContain('data-sharing-invite-locked')
        ->toContain('Inviting people is a Premium feature.')
        ->not->toContain('action="'.localizedRoute('localized.piggy-banks.invites.store', ['piggy_id' => $piggyBank->id]).'"');
});

it('refuses to create a link for an owner without premium', function () {
    [$owner, $piggyBank] = inviteLockOwnerBank();

    actingAs($owner)
        ->post("/en/piggy-banks/$piggyBank->id/invites", ['label' => 'Mum'])
        ->assertRedirect("/en/piggy-banks/$piggyBank->id#sharing")
        ->assertSessionHas('error', 'Inviting people is a Premium feature.')
        ->assertSessionMissing('new_invite_id');

    expect(PiggyBankInvite::count())->toBe(0);
});

it('shows the Invite button and creates a link while invites are free', function () {
    config()->set('features.tiers.shared_piggy_bank_invites', 'free');
    [$owner, $piggyBank] = inviteLockOwnerBank();

    expect(actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->getContent())
        ->not->toContain('data-sharing-invite-locked')
        ->toContain(__('share_invite_someone'));

    actingAs($owner)->post("/en/piggy-banks/$piggyBank->id/invites")->assertSessionHas('new_invite_id');

    expect(PiggyBankInvite::count())->toBe(1);
});

it('still lets someone without premium join through a link made before launch', function () {
    [, $piggyBank] = inviteLockOwnerBank();
    $invite = PiggyBankInvite::factory()->for($piggyBank)->create();
    $user = User::factory()->create();

    actingAs($user)->get("/en/join/$invite->token_encrypted");
    actingAs($user)->post('/en/join', ['name' => 'Can'])
        ->assertRedirect(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]));

    expect($piggyBank->members()->whereKey($user->id)->exists())->toBeTrue();
});

it('offers an owner without premium a way to Premium under the lock line, behind data-purchase', function () {
    [$owner, $piggyBank] = inviteLockOwnerBank();

    $html = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();
    $afterLock = substr($html, strpos($html, 'data-sharing-invite-locked'));

    expect($afterLock)->toMatch('#^.*?</p>\s*<a data-purchase href="'.preg_quote(localizedRoute('localized.pricing'), '#').'"[^>]*>\s*See Premium\s*</a>#s');
});

it('shows a viewer with premium the In your Premium chip instead of the badge, and the Invite button', function () {
    [$owner, $piggyBank] = inviteLockOwnerBank();
    $owner->premiumGrants()->create(PremiumGrant::factory()->raw(['user_id' => $owner->id]));

    $html = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();
    $card = substr($html, strpos($html, 'id="sharing"'));

    expect($card)->toContain('In your Premium')
        ->toContain(__('share_invite_someone'))
        ->not->toContain('data-sharing-invite-locked')
        ->not->toContain(e(__('features.shared_piggy_bank_invites.premium')))
        ->not->toContain('See Premium');
});

it('keeps the badge and its note for a viewer without premium', function () {
    [$owner, $piggyBank] = inviteLockOwnerBank();

    $card = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

    expect($card)->toContain(e(__('features.shared_piggy_bank_invites.premium')))
        ->not->toContain('In your Premium');
});

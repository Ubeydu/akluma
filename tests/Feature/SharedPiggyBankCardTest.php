<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankInvite;
use App\Models\User;
use App\Models\Vault;

use function Pest\Laravel\actingAs;

/*
 * The compact sharing card on a classic piggy bank page and what a member does not see
 * (#576). The card mirrors the server's checks; SharedPiggyBankAccessTest covers the checks.
 * The word "Remove" alone is never asserted: the chat panel on every page has a "Remove
 * picture" button.
 */

beforeEach(fn () => app()->setLocale('en'));

function cardTestPage(User $viewer, PiggyBank $piggyBank): string
{
    return actingAs($viewer)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();
}

it('shows the owner of a piggy bank nobody joined Invite and the folded note on what changes', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    $html = cardTestPage($owner, $piggyBank);

    expect($html)->toContain('id="sharing"')
        ->toContain(__('feature_badge.early_access'))
        ->toContain(e(__('features.shared_piggy_bank_invites.early_access')))
        ->toContain(__('share_unshared_intro', ['max' => 5]))
        ->toContain(__('share_invite_someone'))
        ->toContain('action="'.localizedRoute('localized.piggy-banks.invites.store', ['piggy_id' => $piggyBank->id]).'"')
        ->toContain('data-sharing-before-join')
        ->toContain(__('share_what_changes'))
        ->toContain('href="'.localizedRoute('localized.dashboard').'"')
        ->toContain('href="'.localizedRoute('localized.statistics').'"')
        ->toContain(e(__('dashboard_money_heading')))
        ->not->toContain(__('share_who_can'))
        ->not->toContain('data-piggy-bank-shared');
});

it('shows no card on a done piggy bank nobody joined', function () {
    $owner = User::factory()->create();
    $done = PiggyBank::factory()->for($owner)->classic()->create(['status' => 'done']);

    expect(cardTestPage($owner, $done))->not->toContain('id="sharing"');
});

it('tells the owner of a piggy bank in a vault to take it out first', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create(['vault_id' => Vault::factory()->for($owner)->create()->id]);

    expect(cardTestPage($owner, $piggyBank))
        ->toContain('data-sharing-vault-blocks')
        ->not->toContain(__('share_invite_someone'));
});

it('shows the owner the people with a menu each, folded unused links with Copy and Cancel, and Leave', function () {
    $owner = User::factory()->create(['name' => 'Ayşe Demir']);
    $member = User::factory()->create(['name' => 'Can Yılmaz']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create();
    $invite = PiggyBankInvite::factory()->for($piggyBank)->create(['label' => 'Mum']);

    $html = cardTestPage($owner, $piggyBank);

    expect($html)->toContain('data-piggy-bank-shared')
        ->toContain(__('share_people_count_many', ['count' => 2]))
        ->toContain(__('share_since', ['date' => $piggyBank->shared_at->timezone($owner->timezone ?: 'UTC')->translatedFormat('d M Y')]))
        ->toContain(e(__('share_person_you', ['name' => 'Ayşe Demir'])))
        ->toContain('>AD</span>')
        ->toContain(__('share_role_owner'))
        ->toContain('data-sharing-member="'.$member->id.'"')
        ->toContain(e(__('share_options_for', ['name' => 'Can Yılmaz'])))
        ->toContain(__('share_remove_menu'))
        ->toContain(__('share_pending_count_one', ['count' => 1]))
        ->toContain('data-sharing-invite="'.$invite->id.'"')
        ->toContain(__('share_link_for', ['label' => 'Mum']))
        ->toContain($invite->token_encrypted)
        ->toContain(__('share_cancel_link_aria'))
        ->toContain(__('share_places_left_many', ['count' => 3]))
        ->toContain(__('share_who_can'))
        ->toContain(__('share_rules_owner_you'))
        ->toContain(e(__('share_leave_text_owner', ['new_owner' => 'Can Yılmaz'])))
        ->not->toContain('data-sharing-before-join');
});

it('shows the new link once, right after it was created', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    actingAs($owner)->post("/en/piggy-banks/$piggyBank->id/invites", ['label' => 'Can']);
    $invite = PiggyBankInvite::sole();

    $first = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->getContent();
    $second = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->getContent();

    expect($first)->toContain('data-sharing-new-invite')
        ->toContain(__('share_ready_title_for', ['label' => 'Can']))
        ->toContain('value="'.localizedRoute('localized.join.link', ['token' => $invite->token_encrypted]).'"')
        ->and($second)->not->toContain('data-sharing-new-invite')
        ->toContain('data-sharing-invite="'.$invite->id.'"');
});

it('opens the invite panel again when the label was refused', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    actingAs($owner)->from("/en/piggy-banks/$piggyBank->id")
        ->post("/en/piggy-banks/$piggyBank->id/invites", ['label' => str_repeat('a', 51)]);

    expect(cardTestPage($owner, $piggyBank))->toContain('showInvite: true');
});

it('says when every place is taken', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith(...User::factory()->count(4)->create()->all())->create();
    PiggyBankInvite::factory()->for($piggyBank)->create();

    expect(cardTestPage($owner, $piggyBank))
        ->toContain(__('share_no_places'))
        ->not->toContain(__('share_invite_someone'));
});

it('shows a member the people, the rules naming the owner and Leave, and none of the owner\'s controls', function () {
    $owner = User::factory()->create(['name' => 'Ayşe Demir']);
    $member = User::factory()->create(['name' => 'Can Yılmaz']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->withClassicReminder()->sharedWith($member)->create();
    PiggyBankInvite::factory()->for($piggyBank)->create(['label' => 'Mum']);

    $html = cardTestPage($member, $piggyBank);

    expect($html)->toContain(e(__('share_person_you', ['name' => 'Can Yılmaz'])))
        ->toContain(e(__('share_rules_owner_named', ['owner' => 'Ayşe Demir'])))
        ->toContain(__('share_leave_link'))
        ->toContain(e(__('share_leave_text_member')))
        ->not->toContain('/members/')
        ->not->toContain(__('share_remove_menu'))
        ->not->toContain(__('share_invite_someone'))
        ->not->toContain(__('share_link_for', ['label' => 'Mum']))
        // The reminder, the vault and Done or Cancel stay the owner's
        ->not->toContain('id="classic-reminder-summary"')
        ->not->toContain('name="classic_reminder_enabled"')
        ->not->toContain('name="vault_id"')
        ->not->toContain('id="piggy-bank-status-'.$piggyBank->id.'"');
});

it('still shows the owner the reminder, the vault select and the status select', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->withClassicReminder()->sharedWith(User::factory()->create())->create();

    expect(cardTestPage($owner, $piggyBank))
        ->toContain('id="classic-reminder-summary"')
        ->toContain('name="vault_id"')
        ->toContain('id="piggy-bank-status-'.$piggyBank->id.'"');
});

it('names the handover for everyone and tells only the new owner the reminder is off', function () {
    $owner = User::factory()->create(['name' => 'Ayşe Demir']);
    $can = User::factory()->create(['name' => 'Can Yılmaz', 'timezone' => 'UTC']);
    $elif = User::factory()->create(['name' => 'Elif Kaya', 'timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->withClassicReminder()->sharedWith($can, $elif)->create();

    actingAs($owner)->post("/en/piggy-banks/$piggyBank->id/leave");

    $date = now()->timezone('UTC')->translatedFormat('d M');

    expect(cardTestPage($can, $piggyBank))
        ->toContain(e(__('share_handover_line_you', ['old_owner' => 'Ayşe Demir', 'date' => $date])))
        ->toContain('data-sharing-reminder-off')
        ->and(cardTestPage($elif, $piggyBank))
        ->toContain(e(__('share_handover_line', ['new_owner' => 'Can Yılmaz', 'old_owner' => 'Ayşe Demir', 'date' => $date])))
        ->not->toContain('data-sharing-reminder-off');
});

it('shows a member the owner\'s reminder, read-only, and says only the owner is emailed', function () {
    $owner = User::factory()->create(['name' => 'Ayşe Demir']);
    $member = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->withClassicReminder('50.00', 'weeks', 2)->sharedWith($member)->create();

    expect(cardTestPage($member, $piggyBank))
        ->toContain('data-member-reminder')
        ->toContain(e($piggyBank->classicReminderSummary()))
        ->toContain(e(__('share_reminder_owner_only', ['owner' => 'Ayşe Demir'])))
        ->not->toContain('name="classic_reminder_enabled"');
});

it('shows a member "Off" and no email line when the owner has no reminder', function () {
    $member = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for(User::factory()->create())->classic()->sharedWith($member)->create();

    expect(cardTestPage($member, $piggyBank))
        ->toContain('data-member-reminder')
        ->not->toContain('share_reminder_owner_only')
        ->not->toContain(__('share_reminder_owner_only', ['owner' => $piggyBank->user->name]));
});

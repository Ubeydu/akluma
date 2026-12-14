<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * The notes on the Dashboard and on Statistics that say what each page counts of shared
 * piggy banks (#576), shown only to someone who owns, belongs to or has moved money in one.
 */

beforeEach(fn () => app()->setLocale('en'));

it('shows both notes to the owner and a member, and the Statistics note to someone who left with money in it', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $leaver = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create();
    PiggyBankTransaction::factory()->create(['piggy_bank_id' => $piggyBank->id, 'user_id' => $leaver->id, 'type' => 'manual_add', 'amount' => 40]);

    foreach ([$owner, $member] as $user) {
        actingAs($user)->get('/en/dashboard')
            ->assertOk()
            ->assertSee('data-shared-note="dashboard"', false)
            ->assertSee(e(__('dashboard_attention_heading')), false)
            ->assertSee('href="'.localizedRoute('localized.statistics').'"', false);

    }

    foreach ([$owner, $member, $leaver] as $user) {
        actingAs($user)->get('/en/statistics')
            ->assertOk()
            ->assertSee('data-shared-note="statistics"', false)
            ->assertSee(e(__('saving_load.heading')), false)
            ->assertSee('href="'.localizedRoute('localized.dashboard').'"', false);
    }

    // Someone who only left money behind owns and belongs to nothing, so their dashboard is
    // the first-run layout, which carries no note
    actingAs($leaver)->get('/en/dashboard')->assertViewHas('hasNoPiggyBanks', true)->assertDontSee('data-shared-note', false);
});

it('keeps the notes after every member has left', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith(User::factory()->create())->create();
    $piggyBank->members()->detach();

    actingAs($owner)->get('/en/dashboard')->assertSee('data-shared-note="dashboard"', false);
});

it('shows neither note to someone who never shared', function () {
    $user = User::factory()->create();
    PiggyBank::factory()->for($user)->classic()->create();

    actingAs($user)->get('/en/dashboard')->assertOk()->assertDontSee('data-shared-note', false);
    actingAs($user)->get('/en/statistics')->assertOk()->assertDontSee('data-shared-note', false);
});

it('shows neither note to a guest on the Statistics example', function () {
    $this->get('/en/statistics')->assertOk()->assertDontSee('data-shared-note', false);
});

it('puts each note at the foot of its page', function () {
    $owner = User::factory()->create();
    PiggyBank::factory()->for($owner)->classic()->sharedWith(User::factory()->create())->create();

    $dashboard = actingAs($owner)->get('/en/dashboard')->getContent();
    $statistics = actingAs($owner)->get('/en/statistics')->getContent();

    expect(strpos($dashboard, 'data-shared-note="dashboard"'))->toBeGreaterThan(strpos($dashboard, e(__('dashboard_goals_title'))))
        ->and(strpos($statistics, 'data-shared-note="statistics"'))->toBeGreaterThan(strpos($statistics, 'statistics/preferences'));
});

<?php

use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * The piggy banks index lists the piggy banks a user owns or has joined, mixed together
 * in the usual order and under the same "hide non-active" toggle, and a shared piggy bank
 * carries the Shared label for its owner and its members alike (#576).
 */

it('lists a joined piggy bank among the member\'s own, in the usual order', function () {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $member = User::factory()->create(['piggy_banks_newest_first' => true]);

    PiggyBank::factory()->for($member)->classic()->create(['name' => 'Older own goal', 'created_at' => '2026-01-01 10:00:00']);
    PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['name' => 'Rome trip', 'created_at' => '2026-02-01 10:00:00']);
    PiggyBank::factory()->for($member)->classic()->create(['name' => 'Newer own goal', 'created_at' => '2026-03-01 10:00:00']);

    actingAs($member)->get('/en/piggy-banks')
        ->assertOk()
        ->assertSeeInOrder(['Newer own goal', 'Rome trip', 'Older own goal']);
});

it('shows the Shared label to the owner and the member, and not on a piggy bank nobody joined', function () {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $member = User::factory()->create();
    PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['name' => 'Rome trip']);
    PiggyBank::factory()->for($owner)->classic()->create(['name' => 'New laptop']);

    $ownerPage = actingAs($owner)->get('/en/piggy-banks')->assertOk()->getContent();
    $memberPage = actingAs($member)->get('/en/piggy-banks')->assertOk()->getContent();

    expect(substr_count($ownerPage, 'data-piggy-bank-shared'))->toBe(1)
        ->and(substr_count($memberPage, 'data-piggy-bank-shared'))->toBe(1)
        ->and($memberPage)->not->toContain('New laptop');
});

it('keeps the Shared label after every member has left', function () {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create();
    $piggyBank->members()->detach($member->id);

    expect(substr_count(actingAs($owner)->get('/en/piggy-banks')->getContent(), 'data-piggy-bank-shared'))->toBe(1);
});

it('does not list someone else\'s piggy bank to a user who has not joined it', function () {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $stranger = User::factory()->create();
    PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['name' => 'Rome trip']);

    actingAs($stranger)->get('/en/piggy-banks')->assertOk()->assertDontSee('Rome trip');
});

it('hides a joined piggy bank that is not active when the toggle is on', function () {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $member = User::factory()->create(['piggy_banks_hide_non_active' => true]);
    PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['name' => 'Rome trip', 'status' => 'done']);
    PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['name' => 'Flat deposit', 'status' => 'active']);

    actingAs($member)->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('Flat deposit')
        ->assertDontSee('Rome trip');
});

it('shows the filtered empty state, not the first-run one, when a member\'s only piggy bank is hidden', function () {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $member = User::factory()->create(['piggy_banks_hide_non_active' => true]);
    PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['status' => 'done']);

    actingAs($member)->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee(__('piggybank.filtered_empty_state.title'))
        ->assertDontSee(__('piggybank.empty_state.title'));
});

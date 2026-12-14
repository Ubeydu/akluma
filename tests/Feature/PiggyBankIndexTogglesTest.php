<?php

use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * Build a piggy bank for the given user with a pinned status, name and creation time.
 *
 * Every value is pinned on purpose. PiggyBankFactory randomises status across all four
 * values and names with faker->words(3, true), and piggy_banks.created_at is a
 * second-precision TIMESTAMP, so an unpinned row makes ordering assertions a dice roll.
 */
function makePiggyBank(User $user, string $status, string $name, string $createdAt): PiggyBank
{
    return PiggyBank::factory()->create([
        'user_id' => $user->id,
        'status' => $status,
        'name' => $name,
        'created_at' => $createdAt,
    ]);
}

// ──────────────────────────────────────────────────
// The index read side
// ──────────────────────────────────────────────────

it('shows every piggy bank newest first by default', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    makePiggyBank($user, 'active', 'Alpha goal', '2026-01-01 10:00:00');
    makePiggyBank($user, 'paused', 'Bravo trip', '2026-02-01 10:00:00');
    makePiggyBank($user, 'done', 'Charlie fund', '2026-03-01 10:00:00');
    makePiggyBank($user, 'cancelled', 'Delta plan', '2026-04-01 10:00:00');

    expect($user->piggy_banks_hide_non_active)->toBeFalse()
        ->and($user->piggy_banks_newest_first)->toBeTrue();

    $response = actingAs($user)->get('/en/piggy-banks')->assertOk();

    expect($response->viewData('piggyBanks')->pluck('name')->all())
        ->toBe(['Delta plan', 'Charlie fund', 'Bravo trip', 'Alpha goal']);
});

it('hides paused, done and cancelled piggy banks when the hide toggle is on', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['piggy_banks_hide_non_active' => true]);

    makePiggyBank($user, 'active', 'Alpha goal', '2026-01-01 10:00:00');
    makePiggyBank($user, 'paused', 'Bravo trip', '2026-02-01 10:00:00');
    makePiggyBank($user, 'done', 'Charlie fund', '2026-03-01 10:00:00');
    makePiggyBank($user, 'cancelled', 'Delta plan', '2026-04-01 10:00:00');

    $response = actingAs($user)->get('/en/piggy-banks')->assertOk();

    expect($response->viewData('piggyBanks')->pluck('name')->all())
        ->toBe(['Alpha goal']);
});

it('reverses the order when the newest first toggle is off', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['piggy_banks_newest_first' => false]);

    makePiggyBank($user, 'active', 'Alpha goal', '2026-01-01 10:00:00');
    makePiggyBank($user, 'paused', 'Bravo trip', '2026-02-01 10:00:00');
    makePiggyBank($user, 'done', 'Charlie fund', '2026-03-01 10:00:00');
    makePiggyBank($user, 'cancelled', 'Delta plan', '2026-04-01 10:00:00');

    $response = actingAs($user)->get('/en/piggy-banks')->assertOk();

    expect($response->viewData('piggyBanks')->pluck('name')->all())
        ->toBe(['Alpha goal', 'Bravo trip', 'Charlie fund', 'Delta plan']);
});

it('shows only active piggy banks oldest first when both toggles are set', function () {
    app()->setLocale('en');
    $user = User::factory()->create([
        'piggy_banks_hide_non_active' => true,
        'piggy_banks_newest_first' => false,
    ]);

    makePiggyBank($user, 'active', 'Alpha goal', '2026-01-01 10:00:00');
    makePiggyBank($user, 'paused', 'Bravo trip', '2026-02-01 10:00:00');
    makePiggyBank($user, 'active', 'Charlie fund', '2026-03-01 10:00:00');
    makePiggyBank($user, 'cancelled', 'Delta plan', '2026-04-01 10:00:00');

    $response = actingAs($user)->get('/en/piggy-banks')->assertOk();

    expect($response->viewData('piggyBanks')->pluck('name')->all())
        ->toBe(['Alpha goal', 'Charlie fund']);
});

// ──────────────────────────────────────────────────
// The save endpoint
// ──────────────────────────────────────────────────

it('persists both toggle states to the user row', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->patch('/en/piggy-banks/list-preferences', [
            'hide_non_active' => '1',
            'newest_first' => '1',
        ])
        ->assertRedirect('/en/piggy-banks');

    expect($user->fresh()->piggy_banks_hide_non_active)->toBeTrue()
        ->and($user->fresh()->piggy_banks_newest_first)->toBeTrue();
});

it('stores false for a checkbox absent from the payload', function () {
    app()->setLocale('en');
    $user = User::factory()->create([
        'piggy_banks_hide_non_active' => true,
        'piggy_banks_newest_first' => true,
    ]);

    actingAs($user)
        ->patch('/en/piggy-banks/list-preferences', [
            'newest_first' => '1',
        ])
        ->assertRedirect('/en/piggy-banks');

    expect($user->fresh()->piggy_banks_hide_non_active)->toBeFalse()
        ->and($user->fresh()->piggy_banks_newest_first)->toBeTrue();
});

it('stores false for a checkbox sent with an explicit falsy value', function () {
    app()->setLocale('en');
    $user = User::factory()->create([
        'piggy_banks_hide_non_active' => true,
        'piggy_banks_newest_first' => true,
    ]);

    actingAs($user)
        ->patch('/en/piggy-banks/list-preferences', [
            'hide_non_active' => '0',
            'newest_first' => '1',
        ])
        ->assertRedirect('/en/piggy-banks');

    expect($user->fresh()->piggy_banks_hide_non_active)->toBeFalse()
        ->and($user->fresh()->piggy_banks_newest_first)->toBeTrue();
});

it('redirects a guest away from the save endpoint', function () {
    app()->setLocale('en');

    $this->patch('/en/piggy-banks/list-preferences', ['newest_first' => '1'])
        ->assertRedirect('/en/login');

    expect(auth()->check())->toBeFalse();
});

// ──────────────────────────────────────────────────
// The filtered empty state
// ──────────────────────────────────────────────────

it('shows its own copy when the filter hides every piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['piggy_banks_hide_non_active' => true]);

    makePiggyBank($user, 'paused', 'Bravo trip', '2026-02-01 10:00:00');
    makePiggyBank($user, 'cancelled', 'Delta plan', '2026-04-01 10:00:00');

    $response = actingAs($user)->get('/en/piggy-banks')->assertOk();

    expect($response->viewData('piggyBanks'))->toBeEmpty()
        ->and($response->viewData('hasHiddenPiggyBanks'))->toBeTrue();

    $response->assertSee('Nothing to show right now');
    $response->assertSee('All your piggy banks are paused, completed or cancelled. Untick the box above to see them.');
    $response->assertDontSee('No Piggy Banks Yet');
    $response->assertDontSee('Create Your Piggy Bank');
});

it('still shows the create your first piggy bank state when the user owns none', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['piggy_banks_hide_non_active' => true]);

    $response = actingAs($user)->get('/en/piggy-banks')->assertOk();

    expect($response->viewData('hasHiddenPiggyBanks'))->toBeFalse();

    $response->assertSee('No Piggy Banks Yet');
    $response->assertDontSee('Nothing to show right now');
});

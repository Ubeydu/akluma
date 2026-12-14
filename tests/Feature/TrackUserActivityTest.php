<?php

use App\Models\User;
use App\Models\UserActivityDay;
use Illuminate\Support\Carbon;

// ──────────────────────────────────────────────────
// Guests
// ──────────────────────────────────────────────────

it('records nothing for guest requests', function () {
    $this->get('/en/about')->assertOk();

    expect(UserActivityDay::query()->count())->toBe(0);
});

// ──────────────────────────────────────────────────
// last_seen_at
// ──────────────────────────────────────────────────

it('sets last_seen_at on an authenticated request without touching updated_at', function () {
    $this->travelTo(Carbon::parse('2026-08-03 10:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $originalUpdatedAt = $user->updated_at->toDateTimeString();

    $this->travelTo(Carbon::parse('2026-08-03 12:00:00', 'UTC'));
    $expectedSeenAt = now()->toDateTimeString();

    $this->actingAs($user)->get('/en/about')->assertOk();

    $user->refresh();
    expect($user->last_seen_at->toDateTimeString())->toBe($expectedSeenAt)
        ->and($user->updated_at->toDateTimeString())->toBe($originalUpdatedAt);
});

it('throttles last_seen_at writes to one per five minutes', function () {
    $this->travelTo(Carbon::parse('2026-08-03 12:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)->get('/en/about')->assertOk();
    $firstSeenAt = now()->toDateTimeString();

    $this->travel(2)->minutes();
    $this->actingAs($user)->get('/en/about')->assertOk();

    expect($user->refresh()->last_seen_at->toDateTimeString())->toBe($firstSeenAt);

    $this->travel(4)->minutes();
    $this->actingAs($user)->get('/en/about')->assertOk();

    expect($user->refresh()->last_seen_at->toDateTimeString())->toBe(now()->toDateTimeString());
});

// ──────────────────────────────────────────────────
// Activity days
// ──────────────────────────────────────────────────

it('creates an unflagged day row on a plain authenticated request', function () {
    $this->travelTo(Carbon::parse('2026-08-03 12:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)->get('/en/about')->assertOk();

    $this->assertDatabaseHas('user_activity_days', [
        'user_id' => $user->id,
        'date' => '2026-08-03',
        'via_app' => false,
        'via_web' => false,
    ]);
    expect(UserActivityDay::query()->count())->toBe(1);
});

it('stamps via_app on the day row when the TWA launch referrer appears', function () {
    $this->travelTo(Carbon::parse('2026-08-03 12:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)
        ->get('/en/about', ['referer' => 'android-app://com.akluma.app'])
        ->assertOk();

    $this->assertDatabaseHas('user_activity_days', [
        'user_id' => $user->id,
        'date' => '2026-08-03',
        'via_app' => true,
        'via_web' => false,
    ]);
});

it('accepts the source=twa query parameter as an app launch signal', function () {
    $this->travelTo(Carbon::parse('2026-08-03 12:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)
        ->get('/en/about?source=twa')
        ->assertOk();

    $this->assertDatabaseHas('user_activity_days', [
        'user_id' => $user->id,
        'date' => '2026-08-03',
        'via_app' => true,
    ]);
});

it('does not carry the app flag to later days without a fresh launch signal', function () {
    $this->travelTo(Carbon::parse('2026-08-03 12:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)
        ->get('/en/about', ['referer' => 'android-app://com.akluma.app'])
        ->assertOk();

    $this->travelTo(Carbon::parse('2026-08-04 12:00:00', 'UTC'));

    $this->actingAs($user)->get('/en/about')->assertOk();

    $this->assertDatabaseHas('user_activity_days', [
        'user_id' => $user->id,
        'date' => '2026-08-04',
        'via_app' => false,
    ]);
});

it('stamps via_app on the existing row when a launch follows plain activity the same day', function () {
    $this->travelTo(Carbon::parse('2026-08-03 09:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)->get('/en/about')->assertOk();

    $this->travelTo(Carbon::parse('2026-08-03 18:00:00', 'UTC'));

    $this->actingAs($user)
        ->get('/en/about', ['referer' => 'android-app://com.akluma.app'])
        ->assertOk();

    $this->assertDatabaseHas('user_activity_days', [
        'user_id' => $user->id,
        'date' => '2026-08-03',
        'via_app' => true,
        'via_web' => false,
    ]);
    expect(UserActivityDay::query()->count())->toBe(1);
});

// ──────────────────────────────────────────────────
// Launch-signal cookie bridge
// ──────────────────────────────────────────────────

it('queues a JS-readable twa_launch cookie on a launch signal', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)
        ->get('/en/about', ['referer' => 'android-app://com.akluma.app'])
        ->assertOk()
        ->assertPlainCookie('twa_launch', '1');
});

it('does not set the twa_launch cookie on plain requests', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)
        ->get('/en/about')
        ->assertOk()
        ->assertCookieMissing('twa_launch');
});

it('carries the launch signal across the root redirect via the cookie', function () {
    $this->get('/?source=twa')
        ->assertRedirect()
        ->assertPlainCookie('twa_launch', '1');
});

it('carries the launch signal across the root redirect for a signed-in user', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    $this->actingAs($user)
        ->get('/?source=twa')
        ->assertRedirect('/en/piggy-banks')
        ->assertPlainCookie('twa_launch', '1');
});

it('buckets the day in the user timezone, not UTC', function () {
    $this->travelTo(Carbon::parse('2026-08-03 02:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'America/New_York']);

    $this->actingAs($user)->get('/en/about')->assertOk();

    $this->assertDatabaseHas('user_activity_days', [
        'user_id' => $user->id,
        'date' => '2026-08-02',
    ]);
});

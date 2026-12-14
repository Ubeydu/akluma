<?php

use App\Models\User;
use App\Models\UserActivityDay;

test('user detail shows the 30-day activity strip with per-day tooltips', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    UserActivityDay::factory()->viaApp()->create([
        'user_id' => $user->id,
        'date' => now()->subDay()->toDateString(),
        'seconds_via_app' => 120,
    ]);
    UserActivityDay::factory()->create([
        'user_id' => $user->id,
        'date' => now()->subDays(2)->toDateString(),
        'seconds_via_web' => 30,
    ]);

    $response = $this->actingAs($admin)->get("/admin/users/{$user->id}");

    $response->assertOk();
    $response->assertSee(now()->subDay()->format('M j').' · app 2m');
    $response->assertSee(now()->subDays(2)->format('M j').' · web 30s');
    $response->assertSeeText('Activity — last 30 days');
});

test('a day row with no source flags shows as seen with unknown source', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    UserActivityDay::factory()->create([
        'user_id' => $user->id,
        'date' => now()->subDays(3)->toDateString(),
        'via_app' => false,
        'via_web' => false,
        'seconds_via_web' => 0,
    ]);

    $response = $this->actingAs($admin)->get("/admin/users/{$user->id}");

    $response->assertOk();
    $response->assertSee(now()->subDays(3)->format('M j').' · seen, source unknown');
});

test('user detail shows lifetime activity totals beyond the 30-day strip', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    UserActivityDay::factory()->viaApp()->create([
        'user_id' => $user->id,
        'date' => now()->subDays(40)->toDateString(),
        'seconds_via_app' => 3660,
    ]);
    UserActivityDay::factory()->create([
        'user_id' => $user->id,
        'date' => now()->subDay()->toDateString(),
        'seconds_via_web' => 90,
    ]);

    $response = $this->actingAs($admin)->get("/admin/users/{$user->id}");

    $response->assertOk();
    $response->assertSeeText('Active Days Total');
    $response->assertSeeText('2');
    $response->assertSeeText('app 1h 1m · web 1m');
});

test('days outside the 30-day window and days without rows render as no activity', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    UserActivityDay::factory()->viaApp()->create([
        'user_id' => $user->id,
        'date' => now()->subDays(35)->toDateString(),
        'seconds_via_app' => 300,
    ]);

    $response = $this->actingAs($admin)->get("/admin/users/{$user->id}");

    $response->assertOk();
    // The lifetime totals on the card DO include this old row ("app 5m"),
    // so absence is asserted on the strip's tooltip for that specific day.
    $response->assertDontSee(now()->subDays(35)->format('M j').' · app 5m');
    $response->assertSee(now()->format('M j').' · no activity');
});

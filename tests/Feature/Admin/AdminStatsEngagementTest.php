<?php

use App\Models\User;
use App\Models\UserActivityDay;

test('active user cards count distinct users per window', function () {
    $admin = User::factory()->admin()->create();
    $recent = User::factory()->create();
    UserActivityDay::factory()->create(['user_id' => $recent->id, 'date' => now()->subDays(2)->toDateString()]);
    UserActivityDay::factory()->create(['user_id' => $recent->id, 'date' => now()->subDays(4)->toDateString()]);
    $midWindow = User::factory()->create();
    UserActivityDay::factory()->create(['user_id' => $midWindow->id, 'date' => now()->subDays(10)->toDateString()]);
    $old = User::factory()->create();
    UserActivityDay::factory()->create(['user_id' => $old->id, 'date' => now()->subDays(25)->toDateString()]);
    User::factory()->create();

    $response = $this->actingAs($admin)->get('/admin');

    // The acting admin's own request creates an activity row for today,
    // which the counts leave out because admins are not organic users.
    $response->assertOk();
    $engagement = $response->viewData('engagement');
    expect($engagement['active_7'])->toBe(1)
        ->and($engagement['active_14'])->toBe(2)
        ->and($engagement['active_30'])->toBe(3);
});

test('time split sums measured seconds across all users', function () {
    $admin = User::factory()->admin()->create();
    $userA = User::factory()->create();
    UserActivityDay::factory()->viaApp()->create([
        'user_id' => $userA->id,
        'date' => now()->subDay()->toDateString(),
        'seconds_via_app' => 3700,
    ]);
    $userB = User::factory()->create();
    UserActivityDay::factory()->create([
        'user_id' => $userB->id,
        'date' => now()->subDays(2)->toDateString(),
        'seconds_via_web' => 120,
    ]);

    $response = $this->actingAs($admin)->get('/admin');

    $response->assertOk();
    $engagement = $response->viewData('engagement');
    expect($engagement['app_seconds'])->toBe(3700)
        ->and($engagement['web_seconds'])->toBe(120);
    $response->assertSeeText('app 1h 1m');
});

test('registrations trend covers the last 14 days from user creation dates', function () {
    $admin = User::factory()->admin()->create(['created_at' => now()->subDays(40)]);
    User::factory()->create(['created_at' => now()->subDays(3)]);
    User::factory()->create(['created_at' => now()->subDays(3)]);
    User::factory()->create(['created_at' => now()->subDays(20)]);

    $response = $this->actingAs($admin)->get('/admin');

    $response->assertOk();
    $trend = $response->viewData('registrationsTrend');
    expect($trend)->toHaveCount(14)
        ->and($trend->sum('count'))->toBe(2)
        ->and($trend->firstWhere('label', now()->subDays(3)->format('M j'))['count'])->toBe(2);
});

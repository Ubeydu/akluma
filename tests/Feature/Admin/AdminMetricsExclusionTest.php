<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Models\UserActivityDay;

test('admin can exclude a user from the metrics', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    $this->actingAs($admin)->patch("/admin/users/{$user->id}/exclude")->assertRedirect();

    expect($user->fresh()->excluded_from_metrics)->toBeTrue();
});

test('admin can count an excluded user in the metrics again', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->excluded()->create();

    $this->actingAs($admin)->patch("/admin/users/{$user->id}/include")->assertRedirect();

    expect($user->fresh()->excluded_from_metrics)->toBeFalse();
});

test('regular user cannot toggle the exclusion', function () {
    $user = User::factory()->create();
    $target = User::factory()->create();

    $this->actingAs($user)->patch("/admin/users/{$target->id}/exclude")->assertForbidden();

    expect($target->fresh()->excluded_from_metrics)->toBeFalse();
});

test('the exclusion flag cannot be mass assigned', function () {
    $user = User::factory()->create();

    $user->update(['excluded_from_metrics' => true]);

    expect($user->fresh()->excluded_from_metrics)->toBeFalse();
});

test('new users are counted in the metrics by default', function () {
    expect(User::factory()->create()->fresh()->excluded_from_metrics)->toBeFalse();
});

test('user detail shows the excluded badge and the matching toggle', function () {
    $admin = User::factory()->admin()->create();
    $excluded = User::factory()->excluded()->create();
    $counted = User::factory()->create();

    $this->actingAs($admin)->get("/admin/users/{$excluded->id}")
        ->assertOk()
        ->assertSeeText('Excluded')
        ->assertSeeText('Count in Metrics')
        ->assertDontSeeText('Exclude from Metrics');

    $this->actingAs($admin)->get("/admin/users/{$counted->id}")
        ->assertOk()
        ->assertDontSeeText('Excluded')
        ->assertSeeText('Exclude from Metrics');
});

test('users list shows the excluded badge only on excluded accounts', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->excluded()->create(['email' => 'tester@example.com']);
    User::factory()->create(['email' => 'organic@example.com']);
    $badge = 'title="Left out of every admin number">Excluded</span>';

    $this->actingAs($admin)->get('/admin/users?excluded=show&search=tester')
        ->assertOk()
        ->assertSee($badge, false);

    $this->actingAs($admin)->get('/admin/users?search=organic')
        ->assertOk()
        ->assertDontSee($badge, false);
});

test('users list hides excluded accounts by default and can show them or only them', function (?string $filter, array $visible, array $hidden) {
    $admin = User::factory()->admin()->create(['email' => 'boss@example.com']);
    User::factory()->excluded()->create(['email' => 'tester@example.com']);
    User::factory()->create(['email' => 'organic@example.com']);

    $response = $this->actingAs($admin)->get('/admin/users'.($filter ? "?excluded={$filter}" : ''));

    $response->assertOk();
    foreach ($visible as $email) {
        $response->assertSeeText($email);
    }
    foreach ($hidden as $email) {
        $response->assertDontSeeText($email);
    }
})->with([
    'default' => [null, ['organic@example.com', 'boss@example.com'], ['tester@example.com']],
    'show' => ['show', ['organic@example.com', 'tester@example.com', 'boss@example.com'], []],
    'only' => ['only', ['tester@example.com'], ['organic@example.com']],
    'unknown value falls back to hidden' => ['bogus', ['organic@example.com'], ['tester@example.com']],
]);

test('every behavioural number on the stats page leaves out excluded and admin accounts', function () {
    $admin = User::factory()->admin()->create(['created_at' => now()->subDays(40)]);
    $excluded = User::factory()->excluded()->create(['created_at' => now()->subDays(2)]);
    $organic = User::factory()->create(['created_at' => now()->subDays(2)]);

    foreach ([$admin, $excluded, $organic] as $owner) {
        $piggyBank = PiggyBank::factory()->create(['user_id' => $owner->id, 'status' => 'active']);
        ScheduledSaving::factory()->create(['piggy_bank_id' => $piggyBank->id]);
        UserActivityDay::factory()->create([
            'user_id' => $owner->id,
            'date' => now()->subDay()->toDateString(),
            'seconds_via_app' => 100,
            'seconds_via_web' => 10,
        ]);
    }

    $response = $this->actingAs($admin)->get('/admin');

    $response->assertOk();
    $stats = $response->viewData('stats');
    $engagement = $response->viewData('engagement');
    expect($stats['total_users'])->toBe(1)
        ->and($stats['total_piggy_banks'])->toBe(1)
        ->and($stats['active_piggy_banks'])->toBe(1)
        ->and($stats['total_scheduled_savings'])->toBe(1)
        ->and($engagement['active_7'])->toBe(1)
        ->and($engagement['active_30'])->toBe(1)
        ->and($engagement['app_seconds'])->toBe(100)
        ->and($engagement['web_seconds'])->toBe(10)
        ->and($response->viewData('registrationsTrend')->sum('count'))->toBe(1);
});

test('new users this month counts organic signups from the first of the month', function () {
    $this->travelTo(now()->setDate(2026, 10, 14));
    $admin = User::factory()->admin()->create(['created_at' => now()->subDays(40)]);
    User::factory()->create(['created_at' => now()->setDate(2026, 10, 1)->startOfDay()]);
    User::factory()->create(['created_at' => now()->setDate(2026, 9, 30)->endOfDay()]);
    User::factory()->excluded()->create(['created_at' => now()->setDate(2026, 10, 5)]);

    $stats = $this->actingAs($admin)->get('/admin')->viewData('stats');

    expect($stats['new_users_this_month'])->toBe(1);
});

test('housekeeping cards count every account', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->admin()->excluded()->create();
    User::factory()->excluded()->suspended()->create();
    User::factory()->create();

    $response = $this->actingAs($admin)->get('/admin');

    $stats = $response->viewData('stats');
    expect($stats['admin_users'])->toBe(2)
        ->and($stats['suspended_users'])->toBe(1)
        ->and($stats['excluded_users'])->toBe(2)
        ->and($stats['total_users'])->toBe(1);
    $response->assertSeeText('Excluded Users');
});

test('the users list header follows the excluded filter', function (?string $filter, string $header) {
    $admin = User::factory()->admin()->create();
    User::factory()->excluded()->create();
    User::factory()->excluded()->suspended()->create();
    User::factory()->create();

    $this->actingAs($admin)->get('/admin/users'.($filter ? "?excluded={$filter}" : ''))
        ->assertOk()
        ->assertSeeText($header);
})->with([
    'default' => [null, '2 users · 2 active · 2 excluded hidden'],
    'show' => ['show', '4 users · 3 active'],
    'only' => ['only', '2 users · 1 active'],
]);

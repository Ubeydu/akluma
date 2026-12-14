<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;
use App\Models\UserActivityDay;

test('active days column counts rows in the last 30 days regardless of flags', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => 'Tracked Person']);
    UserActivityDay::factory()->create([
        'user_id' => $user->id,
        'date' => now()->subDays(2)->toDateString(),
        'via_app' => false,
        'via_web' => false,
    ]);
    UserActivityDay::factory()->create([
        'user_id' => $user->id,
        'date' => now()->subDays(5)->toDateString(),
    ]);
    UserActivityDay::factory()->create([
        'user_id' => $user->id,
        'date' => now()->subDays(35)->toDateString(),
    ]);

    $response = $this->actingAs($admin)->get('/admin/users');

    $response->assertOk();
    $response->assertSeeText('2 days');
});

test('day rows with both flags false show the unknown badge', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => 'Ghost Visitor']);
    UserActivityDay::factory()->create([
        'user_id' => $user->id,
        'date' => now()->subDay()->toDateString(),
        'via_app' => false,
        'via_web' => false,
    ]);

    $response = $this->actingAs($admin)->get('/admin/users?search=Ghost');

    $response->assertOk();
    $response->assertSeeText('unknown');
});

test('app and web badges both show when both sources were used in the window', function () {
    // The request is scoped via search because the acting admin's own request
    // creates an unattributed activity row (tracking middleware, no heartbeat),
    // which would otherwise render an "unknown" badge on the admin's row.
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => 'Dual Source']);
    UserActivityDay::factory()->viaApp()->create([
        'user_id' => $user->id,
        'date' => now()->subDay()->toDateString(),
    ]);
    UserActivityDay::factory()->create([
        'user_id' => $user->id,
        'date' => now()->subDays(2)->toDateString(),
    ]);

    $response = $this->actingAs($admin)->get('/admin/users?search=Dual');

    $response->assertOk();
    $response->assertSeeText('app');
    $response->assertSeeText('web');
    $response->assertDontSeeText('unknown');
});

test('time column shows 30-day app and web sums for active users', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => 'Timed Person']);
    UserActivityDay::factory()->viaApp()->create([
        'user_id' => $user->id,
        'date' => now()->subDay()->toDateString(),
        'seconds_via_app' => 130,
    ]);
    UserActivityDay::factory()->create([
        'user_id' => $user->id,
        'date' => now()->subDays(2)->toDateString(),
        'seconds_via_web' => 45,
    ]);

    $response = $this->actingAs($admin)->get('/admin/users?search=Timed');

    $response->assertOk();
    $response->assertSeeText('app 2m · web 45s');
});

test('engagement badges on the users list are independent of each other', function () {
    $admin = User::factory()->admin()->create();
    $churned = User::factory()->create(['name' => 'Churned Person']);
    $piggyBank = PiggyBank::factory()->cancelled()->create(['user_id' => $churned->id]);
    PiggyBankTransaction::factory()->manualAdd()->create([
        'user_id' => $churned->id,
        'piggy_bank_id' => $piggyBank->id,
    ]);

    $response = $this->actingAs($admin)->get('/admin/users?search=Churned');

    $response->assertOk();
    $response->assertSeeText('Moved money');
    // The filter dropdown's own labels contain "Active PB", so badge absence
    // is asserted on the aggregates that drive the badge, not the page text.
    $row = $response->viewData('users')->firstWhere('name', 'Churned Person');
    expect((bool) $row->has_active_pb)->toBeFalse()
        ->and((bool) $row->has_moved_money)->toBeTrue();
});

test('users can be sorted by active days', function () {
    $admin = User::factory()->admin()->create();
    $quiet = User::factory()->create(['name' => 'Quiet Person']);
    $busy = User::factory()->create(['name' => 'Busy Person']);
    foreach ([1, 2, 3] as $daysAgo) {
        UserActivityDay::factory()->create([
            'user_id' => $busy->id,
            'date' => now()->subDays($daysAgo)->toDateString(),
        ]);
    }

    $response = $this->actingAs($admin)->get('/admin/users?sort=active_days&dir=desc');

    $response->assertOk();
    $response->assertSeeTextInOrder(['Busy Person', 'Quiet Person']);

    $response = $this->actingAs($admin)->get('/admin/users?sort=active_days&dir=asc');

    $response->assertSeeTextInOrder(['Quiet Person', 'Busy Person']);
});

test('sorting by last seen puts never-seen users last in both directions', function () {
    $admin = User::factory()->admin()->create(['last_seen_at' => now()->subMinutes(30)]);
    $recent = User::factory()->create(['name' => 'Recent Person', 'last_seen_at' => now()->subHours(2)]);
    $stale = User::factory()->create(['name' => 'Stale Person', 'last_seen_at' => now()->subDays(10)]);
    $never = User::factory()->create(['name' => 'Never Person', 'last_seen_at' => null]);

    $response = $this->actingAs($admin)->get('/admin/users?sort=last_seen&dir=desc');

    $response->assertOk();
    $response->assertSeeTextInOrder(['Recent Person', 'Stale Person', 'Never Person']);

    $response = $this->actingAs($admin)->get('/admin/users?sort=last_seen&dir=asc');

    $response->assertSeeTextInOrder(['Stale Person', 'Recent Person', 'Never Person']);
});

test('an invalid sort parameter falls back to newest first', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->create(['name' => 'Older Person', 'created_at' => now()->subDays(5)]);
    User::factory()->create(['name' => 'Newer Person', 'created_at' => now()->subDay()]);

    $response = $this->actingAs($admin)->get('/admin/users?sort=drop_tables&dir=sideways');

    $response->assertOk();
    $response->assertSeeTextInOrder(['Newer Person', 'Older Person']);
});

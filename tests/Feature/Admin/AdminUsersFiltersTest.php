<?php

use App\Models\Cohort;
use App\Models\CohortEntry;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;
use App\Models\UserActivityDay;

test('inactive filter shows users with no visit in the last N days, never-seen users included', function () {
    $admin = User::factory()->admin()->create();
    $fresh = User::factory()->create(['name' => 'Fresh Person']);
    UserActivityDay::factory()->create(['user_id' => $fresh->id, 'date' => now()->subDay()->toDateString()]);
    $edge = User::factory()->create(['name' => 'Edge Person']);
    UserActivityDay::factory()->create(['user_id' => $edge->id, 'date' => now()->subDays(6)->toDateString()]);
    $stale = User::factory()->create(['name' => 'Stale Person']);
    UserActivityDay::factory()->create(['user_id' => $stale->id, 'date' => now()->subDays(7)->toDateString()]);
    User::factory()->create(['name' => 'Never Person', 'last_seen_at' => null]);

    $response = $this->actingAs($admin)->get('/admin/users?inactive=7');

    $response->assertOk();
    $response->assertSeeText('Stale Person');
    $response->assertSeeText('Never Person');
    $response->assertDontSeeText('Fresh Person');
    $response->assertDontSeeText('Edge Person');
});

test('inactive filter reads visit records, not the last seen time', function () {
    $admin = User::factory()->admin()->create();
    $visited = User::factory()->create(['name' => 'Visited Person', 'last_seen_at' => now()->subDays(20)]);
    UserActivityDay::factory()->create(['user_id' => $visited->id, 'date' => now()->subDay()->toDateString()]);
    User::factory()->create(['name' => 'Seen Only Person', 'last_seen_at' => now()->subHour()]);

    $response = $this->actingAs($admin)->get('/admin/users?inactive=3');

    $response->assertOk();
    $response->assertDontSeeText('Visited Person');
    $response->assertSeeText('Seen Only Person');
});

test('inactive filter rejects arbitrary day values', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->create(['name' => 'Fresh Person', 'last_seen_at' => now()->subDay()]);

    $response = $this->actingAs($admin)->get('/admin/users?inactive=9999');

    $response->assertOk();
    $response->assertSeeText('Fresh Person');
});

test('active piggy bank filter separates users with and without active piggy banks', function () {
    $admin = User::factory()->admin()->create();
    $withActive = User::factory()->create(['name' => 'Saver Person']);
    PiggyBank::factory()->active()->create(['user_id' => $withActive->id]);
    $withCancelled = User::factory()->create(['name' => 'Quitter Person']);
    PiggyBank::factory()->cancelled()->create(['user_id' => $withCancelled->id]);

    $response = $this->actingAs($admin)->get('/admin/users?active_pb=yes');

    $response->assertOk();
    $response->assertSeeText('Saver Person');
    $response->assertDontSeeText('Quitter Person');

    $response = $this->actingAs($admin)->get('/admin/users?active_pb=no');

    $response->assertSeeText('Quitter Person');
    $response->assertDontSeeText('Saver Person');
});

test('moved money filter counts real transactions and ignores starting amounts', function () {
    $admin = User::factory()->admin()->create();
    $mover = User::factory()->create(['name' => 'Mover Person']);
    PiggyBankTransaction::factory()->manualAdd()->create([
        'user_id' => $mover->id,
        'piggy_bank_id' => PiggyBank::factory()->create(['user_id' => $mover->id])->id,
    ]);
    $starter = User::factory()->create(['name' => 'Starter Person']);
    PiggyBankTransaction::factory()->startingAmount()->create([
        'user_id' => $starter->id,
        'piggy_bank_id' => PiggyBank::factory()->create(['user_id' => $starter->id])->id,
    ]);

    $response = $this->actingAs($admin)->get('/admin/users?moved_money=yes');

    $response->assertOk();
    $response->assertSeeText('Mover Person');
    $response->assertDontSeeText('Starter Person');

    $response = $this->actingAs($admin)->get('/admin/users?moved_money=no');

    $response->assertSeeText('Starter Person');
    $response->assertDontSeeText('Mover Person');
});

test('cohort filter shows only users on the cohort list, matching email case-insensitively', function () {
    $admin = User::factory()->admin()->create();
    $member = User::factory()->create(['name' => 'Member Person', 'email' => 'Member@Example.com']);
    User::factory()->create(['name' => 'Outsider Person']);
    $cohort = Cohort::factory()->create();
    CohortEntry::factory()->create(['cohort_id' => $cohort->id, 'email' => 'member@example.com']);

    $response = $this->actingAs($admin)->get("/admin/users?cohort={$cohort->id}");

    $response->assertOk();
    $response->assertSeeText('Member Person');
    $response->assertDontSeeText('Outsider Person');
});

test('an unknown cohort id is ignored', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->create(['name' => 'Anyone Person']);

    $response = $this->actingAs($admin)->get('/admin/users?cohort=999');

    $response->assertOk();
    $response->assertSeeText('Anyone Person');
});

test('filters compose with search', function () {
    $admin = User::factory()->admin()->create();
    $match = User::factory()->create(['name' => 'Findable Saver']);
    PiggyBank::factory()->active()->create(['user_id' => $match->id]);
    $wrongName = User::factory()->create(['name' => 'Other Saver']);
    PiggyBank::factory()->active()->create(['user_id' => $wrongName->id]);
    User::factory()->create(['name' => 'Findable Idler']);

    $response = $this->actingAs($admin)->get('/admin/users?search=Findable&active_pb=yes');

    $response->assertOk();
    $response->assertSeeText('Findable Saver');
    $response->assertDontSeeText('Other Saver');
    $response->assertDontSeeText('Findable Idler');
});

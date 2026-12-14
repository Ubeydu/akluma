<?php

use App\Models\Cohort;
use App\Models\CohortEntry;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;
use App\Models\UserActivityDay;

test('funnel matches registered users to entries case-insensitively and shows their activity', function () {
    $admin = User::factory()->admin()->create();
    $member = User::factory()->create(['name' => 'Maryam Khan', 'email' => 'Maryam@Example.com']);
    UserActivityDay::factory()->create([
        'user_id' => $member->id,
        'date' => now()->subDay()->toDateString(),
        'seconds_via_web' => 240,
    ]);
    UserActivityDay::factory()->viaApp()->create([
        'user_id' => $member->id,
        'date' => now()->subDays(3)->toDateString(),
        'seconds_via_app' => 65,
    ]);
    $cohort = Cohort::factory()->create(['start_date' => now()->subDays(10)->toDateString()]);
    CohortEntry::factory()->create(['cohort_id' => $cohort->id, 'email' => 'maryam@example.com']);

    $response = $this->actingAs($admin)->get("/admin/cohorts/{$cohort->id}");

    $response->assertOk();
    $response->assertSeeText('Maryam Khan');
    $response->assertSeeText('2 days');
    $response->assertSeeText('app 1m');
    $response->assertSeeText('web 4m');
    $response->assertDontSeeText('Not registered');
});

test('the funnel window is anchored to the start date, not a rolling 14 days', function () {
    $admin = User::factory()->admin()->create();
    $member = User::factory()->create(['email' => 'veteran@example.com']);
    UserActivityDay::factory()->create([
        'user_id' => $member->id,
        'date' => now()->subDays(20)->toDateString(),
        'seconds_via_web' => 300,
    ]);
    UserActivityDay::factory()->create([
        'user_id' => $member->id,
        'date' => now()->subDays(30)->toDateString(),
        'seconds_via_web' => 60,
    ]);
    $cohort = Cohort::factory()->create(['start_date' => now()->subDays(25)->toDateString()]);
    CohortEntry::factory()->create(['cohort_id' => $cohort->id, 'email' => 'veteran@example.com']);

    $response = $this->actingAs($admin)->get("/admin/cohorts/{$cohort->id}");

    $response->assertOk();
    $response->assertSeeText('1 day');
    $response->assertSeeText('web 5m');
});

test('the engagement window start date can be updated but not set in the future', function () {
    $admin = User::factory()->admin()->create();
    $cohort = Cohort::factory()->create();

    $response = $this->actingAs($admin)->patch("/admin/cohorts/{$cohort->id}", [
        'start_date' => now()->subDays(5)->toDateString(),
    ]);

    $response->assertRedirect();
    expect($cohort->fresh()->start_date->toDateString())->toBe(now()->subDays(5)->toDateString());

    $response = $this->actingAs($admin)->patch("/admin/cohorts/{$cohort->id}", [
        'start_date' => now()->addDay()->toDateString(),
    ]);

    $response->assertSessionHasErrors('start_date');
});

test('entries without an account show as not registered', function () {
    $admin = User::factory()->admin()->create();
    $cohort = Cohort::factory()->create();
    CohortEntry::factory()->create(['cohort_id' => $cohort->id, 'email' => 'ghost@example.com']);

    $response = $this->actingAs($admin)->get("/admin/cohorts/{$cohort->id}");

    $response->assertOk();
    $response->assertSeeText('ghost@example.com');
    $response->assertSeeText('Not registered');
});

test('google users count as verified and unverified email users do not', function () {
    $admin = User::factory()->admin()->create();
    $googleUser = User::factory()->googleOAuth()->create(['email' => 'google@example.com']);
    $cohort = Cohort::factory()->create();
    CohortEntry::factory()->create(['cohort_id' => $cohort->id, 'email' => 'google@example.com']);

    $response = $this->actingAs($admin)->get("/admin/cohorts/{$cohort->id}");

    $response->assertOk();
    $response->assertSeeText('Yes');

    $unverified = User::factory()->unverified()->create(['email' => 'unverified@example.com']);
    $otherCohort = Cohort::factory()->create();
    CohortEntry::factory()->create(['cohort_id' => $otherCohort->id, 'email' => 'unverified@example.com']);

    $response = $this->actingAs($admin)->get("/admin/cohorts/{$otherCohort->id}");

    $response->assertOk();
    $response->assertDontSeeText('Yes');
});

test('moved money badge shows independently of active piggy bank', function () {
    $admin = User::factory()->admin()->create();
    $churned = User::factory()->create(['email' => 'churned@example.com']);
    $piggyBank = PiggyBank::factory()->cancelled()->create(['user_id' => $churned->id]);
    PiggyBankTransaction::factory()->manualAdd()->create([
        'user_id' => $churned->id,
        'piggy_bank_id' => $piggyBank->id,
    ]);
    $cohort = Cohort::factory()->create();
    CohortEntry::factory()->create(['cohort_id' => $cohort->id, 'email' => 'churned@example.com']);

    $response = $this->actingAs($admin)->get("/admin/cohorts/{$cohort->id}");

    $response->assertOk();
    $response->assertSeeText('Moved money');
    $response->assertDontSeeText('Active PB');
});

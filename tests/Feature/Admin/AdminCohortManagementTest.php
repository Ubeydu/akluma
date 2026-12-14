<?php

use App\Models\Cohort;
use App\Models\CohortEntry;
use App\Models\User;

test('guests and regular users cannot access cohorts', function () {
    $this->get('/admin/cohorts')->assertRedirect();

    $user = User::factory()->create();
    $this->actingAs($user)->get('/admin/cohorts')->assertForbidden();
});

test('admin sees the cohorts list', function () {
    $admin = User::factory()->admin()->create();
    Cohort::factory()->create(['name' => 'Family testers']);

    $response = $this->actingAs($admin)->get('/admin/cohorts');

    $response->assertOk();
    $response->assertSeeText('Family testers');
});

test('admin can create a cohort with pasted emails in mixed formats', function () {
    $admin = User::factory()->admin()->create();

    $blob = "One@Example.com\ntwo@example.com, three@example.com;  one@example.com\nnot-an-email";

    $response = $this->actingAs($admin)->post('/admin/cohorts', [
        'name' => 'Play testers',
        'emails' => $blob,
    ]);

    $cohort = Cohort::where('name', 'Play testers')->firstOrFail();
    $response->assertRedirect(route('admin.cohorts.show', $cohort));

    expect($cohort->entries()->pluck('email')->sort()->values()->all())
        ->toBe(['one@example.com', 'three@example.com', 'two@example.com']);
});

test('cohort creation requires a name', function () {
    $admin = User::factory()->admin()->create();

    $response = $this->actingAs($admin)->post('/admin/cohorts', ['name' => '']);

    $response->assertSessionHasErrors('name');
    expect(Cohort::count())->toBe(0);
});

test('adding emails skips ones already on the list case-insensitively', function () {
    $admin = User::factory()->admin()->create();
    $cohort = Cohort::factory()->create();
    CohortEntry::factory()->create(['cohort_id' => $cohort->id, 'email' => 'existing@example.com']);

    $response = $this->actingAs($admin)->post("/admin/cohorts/{$cohort->id}/entries", [
        'emails' => "Existing@Example.com\nfresh@example.com",
    ]);

    $response->assertRedirect();
    expect($cohort->entries()->count())->toBe(2)
        ->and($cohort->entries()->pluck('email'))->toContain('fresh@example.com');
});

test('admin can remove an entry from a cohort', function () {
    $admin = User::factory()->admin()->create();
    $cohort = Cohort::factory()->create();
    $entry = CohortEntry::factory()->create(['cohort_id' => $cohort->id]);

    $response = $this->actingAs($admin)->delete("/admin/cohorts/{$cohort->id}/entries/{$entry->id}");

    $response->assertRedirect();
    expect(CohortEntry::count())->toBe(0);
});

test('an entry cannot be removed through a different cohort', function () {
    $admin = User::factory()->admin()->create();
    $cohort = Cohort::factory()->create();
    $otherCohort = Cohort::factory()->create();
    $entry = CohortEntry::factory()->create(['cohort_id' => $otherCohort->id]);

    $response = $this->actingAs($admin)->delete("/admin/cohorts/{$cohort->id}/entries/{$entry->id}");

    $response->assertNotFound();
    expect(CohortEntry::count())->toBe(1);
});

test('deleting a cohort removes its entries but not user accounts', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email' => 'member@example.com']);
    $cohort = Cohort::factory()->create();
    CohortEntry::factory()->create(['cohort_id' => $cohort->id, 'email' => 'member@example.com']);

    $response = $this->actingAs($admin)->delete("/admin/cohorts/{$cohort->id}");

    $response->assertRedirect(route('admin.cohorts.index'));
    expect(Cohort::count())->toBe(0)
        ->and(CohortEntry::count())->toBe(0)
        ->and($user->fresh())->not->toBeNull();
});

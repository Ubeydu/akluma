<?php

use App\Models\Cohort;
use App\Models\CohortEntry;
use Illuminate\Database\QueryException;

it('has many entries', function () {
    $cohort = Cohort::factory()->create();
    CohortEntry::factory()->count(3)->create(['cohort_id' => $cohort->id]);

    expect($cohort->entries)->toHaveCount(3)
        ->and($cohort->entries->first())->toBeInstanceOf(CohortEntry::class);
});

it('deletes entries when the cohort is deleted', function () {
    $cohort = Cohort::factory()->create();
    CohortEntry::factory()->count(2)->create(['cohort_id' => $cohort->id]);

    $cohort->delete();

    expect(CohortEntry::count())->toBe(0);
});

it('rejects duplicate emails within the same cohort', function () {
    $cohort = Cohort::factory()->create();
    CohortEntry::factory()->create(['cohort_id' => $cohort->id, 'email' => 'tester@example.com']);

    CohortEntry::factory()->create(['cohort_id' => $cohort->id, 'email' => 'tester@example.com']);
})->throws(QueryException::class);

it('rejects case-variant duplicate emails within the same cohort', function () {
    $cohort = Cohort::factory()->create();
    CohortEntry::factory()->create(['cohort_id' => $cohort->id, 'email' => 'tester@example.com']);

    CohortEntry::factory()->create(['cohort_id' => $cohort->id, 'email' => 'Tester@Example.com']);
})->throws(QueryException::class);

it('allows the same email in different cohorts', function () {
    $entryA = CohortEntry::factory()->create(['email' => 'tester@example.com']);
    $entryB = CohortEntry::factory()->create(['email' => 'tester@example.com']);

    expect($entryA->cohort_id)->not->toBe($entryB->cohort_id)
        ->and(CohortEntry::where('email', 'tester@example.com')->count())->toBe(2);
});

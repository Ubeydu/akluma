<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/*
 * The type chip (#594): a stack of coins and "Classic", or a calendar and "Plan", so the two
 * kinds of piggy bank can be told apart at a glance. Assertions anchor on the
 * data-piggy-bank-type attribute and the label, never whole tags, because a dev-mode tool
 * injects data-source into rendered elements (dev-notes/testing-reference.md).
 */

afterEach(function () {
    Carbon::setTestNow();
});

it('marks each card on the piggy banks list with its type', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    PiggyBank::factory()->for($user)->classic()->create(['name' => 'Jar']);
    PiggyBank::factory()->for($user)->create(['type' => 'scheduled', 'status' => 'active', 'name' => 'Laptop']);

    $html = actingAs($user)->get('/en/piggy-banks')->assertOk()->getContent();

    expect(substr_count($html, 'data-piggy-bank-type="classic"'))->toBe(1)
        ->and(substr_count($html, 'data-piggy-bank-type="scheduled"'))->toBe(1)
        ->and($html)->toContain(__('piggy_bank_type_classic'))
        ->and($html)->toContain(__('piggy_bank_type_scheduled'));
});

it('marks the detail page with the piggy bank type', function (string $type) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $factory = PiggyBank::factory()->for($user);
    $piggyBank = ($type === 'classic' ? $factory->classic() : $factory)->create(['type' => $type, 'status' => 'active']);

    actingAs($user)
        ->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertSee('data-piggy-bank-type="'.$type.'"', false);
})->with(['classic', 'scheduled']);

it('shows both chips on the type picker', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['preferred_piggy_bank_type' => null]);

    actingAs($user)
        ->get('/en/create-piggy-bank/choose-type')
        ->assertOk()
        ->assertSeeInOrder(['data-piggy-bank-type="classic"', __('Classic Piggy Bank'), 'data-piggy-bank-type="scheduled"', __('Save with a Plan')], false);
});

it('translates the chip labels', function (string $locale, string $classic, string $scheduled) {
    app()->setLocale($locale);

    expect(__('piggy_bank_type_classic'))->toBe($classic)
        ->and(__('piggy_bank_type_scheduled'))->toBe($scheduled);
})->with([
    'english' => ['en', 'Classic', 'Plan'],
    'french' => ['fr', 'Classique', 'Plan'],
    'turkish' => ['tr', 'Klasik', 'Planlı'],
]);

it('puts the type icon before the name in the dashboard rows', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-08-14 12:00:00');
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $classic = PiggyBank::factory()->for($user)->classic()->create([
        'name' => 'Quiet jar',
        'currency' => 'EUR',
        'created_at' => '2026-01-01 09:00:00',
    ]);
    // Through the factory: created_at is not fillable, so the relation would stamp it now
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $classic->id,
        'user_id' => $user->id,
        'type' => 'manual_add',
        'amount' => 50.00,
        'created_at' => '2026-06-20 09:00:00',
        'updated_at' => '2026-06-20 09:00:00',
    ]);

    $scheduled = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'name' => 'Overdue laptop',
        'currency' => 'EUR',
        'starting_amount' => 0,
        'final_total' => 1000.00,
    ]);
    ScheduledSaving::factory()->create([
        'piggy_bank_id' => $scheduled->id,
        'saving_number' => 1,
        'saving_date' => '2026-08-01',
        'status' => 'pending',
        'amount' => 100.00,
        'archived' => false,
    ]);

    $html = actingAs($user)->get('/en/dashboard')->assertOk()->getContent();

    expect(preg_match('/data-piggy-bank-type="classic".*?Quiet jar/s', $html))->toBe(1)
        ->and(preg_match('/data-piggy-bank-type="scheduled".*?Overdue laptop/s', $html))->toBe(1)
        ->and(preg_match('/class="sr-only"[^>]*>'.__('piggy_bank_type_classic').'</', $html))->toBe(1);
});

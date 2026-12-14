<?php

use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-11-23 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * An active monthly piggy bank whose #1 is due on 23 Nov 2026 and #2 and #3 follow.
 *
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @return array{0: User, 1: PiggyBank, 2: array<int, ScheduledSaving>}
 */
function skipEndpointPiggyBank(): array
{
    $owner = User::factory()->create(['timezone' => 'UTC']);

    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $owner->id,
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'status' => 'active',
        'currency' => 'EUR',
        // Before "today", so #1 is not dated the creation day (#1033)
        'created_at' => '2026-11-01 12:00:00',
        'starting_amount' => null,
        'final_total' => 300,
    ]);

    $savings = [];
    foreach (['2026-11-23', '2026-12-23', '2027-01-23'] as $offset => $date) {
        $savings[$offset + 1] = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => 'pending',
            'amount' => '100.00',
            'archived' => false,
        ]);
    }

    return [$owner, $piggyBank, $savings];
}

function skipEndpointUrl(ScheduledSaving $saving): string
{
    return route('localized.scheduled-savings.skip', ['locale' => 'en', 'periodicSaving' => $saving->id]);
}

it('lets the owner skip a due saving', function () {
    [$owner, , $savings] = skipEndpointPiggyBank();

    actingAs($owner)
        ->patchJson(skipEndpointUrl($savings[1]))
        ->assertSuccessful()
        ->assertJson(['status' => 'skipped', 'piggy_bank_status' => 'active']);

    expect($savings[1]->fresh()->status)->toBe('skipped')
        ->and((string) $savings[2]->fresh()->amount)->toBe('150.00')
        ->and((string) $savings[3]->fresh()->amount)->toBe('150.00');
});

it('forbids a non-owner from skipping someone elses saving', function () {
    [, , $savings] = skipEndpointPiggyBank();
    $attacker = User::factory()->create();

    actingAs($attacker)
        ->patchJson(skipEndpointUrl($savings[1]))
        ->assertForbidden();

    expect($savings[1]->fresh()->status)->toBe('pending')
        ->and((string) $savings[2]->fresh()->amount)->toBe('100.00');
});

it('does not let a guest skip a saving', function () {
    [, , $savings] = skipEndpointPiggyBank();

    $this->patchJson(skipEndpointUrl($savings[1]))
        ->assertUnauthorized();

    expect($savings[1]->fresh()->status)->toBe('pending');
});

it('refuses a saving that is not due yet with a 422', function () {
    [$owner, , $savings] = skipEndpointPiggyBank();

    actingAs($owner)
        ->patchJson(skipEndpointUrl($savings[2]))
        ->assertUnprocessable()
        ->assertJsonStructure(['error']);

    expect($savings[2]->fresh()->status)->toBe('pending');
});

it('refuses when nothing is left to spread onto with a 422', function () {
    [$owner, , $savings] = skipEndpointPiggyBank();
    Carbon::setTestNow('2027-01-23 12:00:00');

    actingAs($owner)
        ->patchJson(skipEndpointUrl($savings[3]))
        ->assertUnprocessable();

    expect($savings[3]->fresh()->status)->toBe('pending');
});

it('refuses to tick or untick a skipped saving from a stale tab', function (string $status) {
    [$owner, $piggyBank, $savings] = skipEndpointPiggyBank();
    $savings[1]->update(['status' => 'skipped']);

    actingAs($owner)
        ->patchJson(route('localized.scheduled-savings.update', ['locale' => 'en', 'periodicSaving' => $savings[1]->id]), [
            'piggy_bank_id' => $piggyBank->id,
            'status' => $status,
            'amount' => 100,
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['error']);

    expect($savings[1]->fresh()->status)->toBe('skipped')
        ->and($piggyBank->transactions()->count())->toBe(0);
})->with(['saved', 'pending']);

it('refuses to tick or untick an archived saving from a tab opened before a recalculation', function (string $status) {
    [$owner, $piggyBank, $savings] = skipEndpointPiggyBank();
    $savings[1]->update(['archived' => true]);

    actingAs($owner)
        ->patchJson(route('localized.scheduled-savings.update', ['locale' => 'en', 'periodicSaving' => $savings[1]->id]), [
            'piggy_bank_id' => $piggyBank->id,
            'status' => $status,
            'amount' => 100,
        ])
        ->assertUnprocessable()
        ->assertJson(['error' => 'This saving was replaced when your schedule changed.']);

    expect($savings[1]->fresh()->status)->toBe('pending')
        ->and($piggyBank->transactions()->count())->toBe(0);
})->with(['saved', 'pending']);

it('still forbids a non-owner from touching a skipped saving', function () {
    [, $piggyBank, $savings] = skipEndpointPiggyBank();
    $savings[1]->update(['status' => 'skipped']);

    actingAs(User::factory()->create())
        ->patchJson(route('localized.scheduled-savings.update', ['locale' => 'en', 'periodicSaving' => $savings[1]->id]), [
            'piggy_bank_id' => $piggyBank->id,
            'status' => 'saved',
            'amount' => 100,
        ])
        ->assertForbidden();
});

it('refuses a second skip of the same saving with a 422', function () {
    [$owner, , $savings] = skipEndpointPiggyBank();

    actingAs($owner)->patchJson(skipEndpointUrl($savings[1]))->assertSuccessful();

    actingAs($owner)
        ->patchJson(skipEndpointUrl($savings[1]))
        ->assertUnprocessable();

    expect((string) $savings[2]->fresh()->amount)->toBe('150.00');
});

it('spreads when the request names no choice, as a tab opened before #1034 sends', function () {
    [$owner, , $savings] = skipEndpointPiggyBank();

    actingAs($owner)
        ->patchJson(skipEndpointUrl($savings[1]))
        ->assertSuccessful()
        ->assertJson(['increases' => [
            $savings[2]->id => MoneyFormatHelper::format(50, 'EUR'),
            $savings[3]->id => MoneyFormatHelper::format(50, 'EUR'),
        ]]);
});

it('lowers the goal when the request chooses it and reports no increases', function () {
    [$owner, $piggyBank, $savings] = skipEndpointPiggyBank();

    $response = actingAs($owner)
        ->patchJson(skipEndpointUrl($savings[1]), ['choice' => 'lower_goal'])
        ->assertSuccessful()
        ->assertJson(['status' => 'skipped', 'piggy_bank_status' => 'active']);

    expect($response->json('increases'))->toBe([])
        ->and($savings[1]->fresh()->status)->toBe('skipped')
        ->and((string) $savings[2]->fresh()->amount)->toBe('100.00')
        ->and($piggyBank->fresh()->current_goal)->toBe(200.0);
});

it('lowers the goal on a due final saving but refuses Spread there', function () {
    [$owner, $piggyBank, $savings] = skipEndpointPiggyBank();
    Carbon::setTestNow('2027-01-23 12:00:00');

    actingAs($owner)
        ->patchJson(skipEndpointUrl($savings[3]), ['choice' => 'spread'])
        ->assertUnprocessable()
        ->assertJson(['error' => __('skip_saving_nothing_to_spread')]);

    actingAs($owner)
        ->patchJson(skipEndpointUrl($savings[3]), ['choice' => 'lower_goal'])
        ->assertSuccessful();

    expect($savings[3]->fresh()->status)->toBe('skipped')
        ->and($piggyBank->fresh()->current_goal)->toBe(200.0);
});

it('refuses an unknown choice and changes nothing', function () {
    [$owner, $piggyBank, $savings] = skipEndpointPiggyBank();

    actingAs($owner)
        ->patchJson(skipEndpointUrl($savings[1]), ['choice' => 'finish_sooner'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('choice');

    expect($savings[1]->fresh()->status)->toBe('pending')
        ->and($piggyBank->fresh()->uptodate_final_total)->toBeNull();
});

it('refuses a saving dated the creation day while that day lasts', function (string $choice) {
    [$owner, $piggyBank, $savings] = skipEndpointPiggyBank();
    $piggyBank->forceFill(['created_at' => '2026-11-23 08:00:00'])->save();

    actingAs($owner)
        ->patchJson(skipEndpointUrl($savings[1]), ['choice' => $choice])
        ->assertUnprocessable()
        ->assertJson(['error' => __('skip_saving_not_available')]);

    expect($savings[1]->fresh()->status)->toBe('pending');
})->with(['spread', 'lower_goal']);

it('refuses either choice on a piggy bank that is not active', function (string $status, string $choice) {
    [$owner, $piggyBank, $savings] = skipEndpointPiggyBank();
    $piggyBank->update(['status' => $status]);

    actingAs($owner)
        ->patchJson(skipEndpointUrl($savings[1]), ['choice' => $choice])
        ->assertUnprocessable();

    expect($savings[1]->fresh()->status)->toBe('pending');
})->with(['paused', 'done', 'cancelled'])->with(['spread', 'lower_goal']);

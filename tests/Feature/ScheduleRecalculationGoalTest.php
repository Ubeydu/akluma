<?php

use App\Enums\ReplanMode;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Services\ScheduleRecalculationService;

/**
 * Guards what a schedule recalculation does to the goal (#470, #585, #1079).
 *
 * The rule since #1079: the new savings end on what is left, the last one smaller or with a
 * leftover under a quarter of the amount folded in, so the goal never grows. A goal enlarged
 * by a recalculation before #1079 is kept. After any recalculation the pending instalments
 * must add up to the remaining amount, because that is the figure the detail page prints
 * beside them.
 *
 * Two defects this pins down. A second recalculation whose instalments divided the
 * remainder exactly used to write NULL over an enlarged goal, shrinking it back to the
 * original while the schedule kept the larger instalments (#585). And the enlarged goal
 * used to be rebuilt from scheduled_savings.amount, which is the planned figure, so an
 * instalment saved with a custom amount made the new goal wrong by the difference.
 */
function recalculationPiggyBank(): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create([
        'status' => 'active',
        'currency' => 'TRY',
        'selected_frequency' => 'months',
        'starting_amount' => 0,
        'final_total' => 1000,
    ]);

    foreach (range(1, 10) as $number) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $number,
            'amount' => 100,
            'saving_date' => now()->addMonths($number)->toDateString(),
        ]);
    }

    return $piggyBank;
}

function markInstalmentSaved(PiggyBank $piggyBank, int $number, ?float $customAmount = null): void
{
    $saving = $piggyBank->scheduledSavings()->where('saving_number', $number)->firstOrFail();
    $saving->update(['status' => 'saved', 'saved_amount' => $customAmount]);

    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'scheduled_saving_id' => $saving->id,
        'type' => 'scheduled_add',
        'amount' => $customAmount ?? $saving->amount,
    ]);
}

function pendingScheduleTotal(PiggyBank $piggyBank): float
{
    return (float) $piggyBank->scheduledSavings()
        ->where('status', 'pending')
        ->where('archived', false)
        ->sum('amount');
}

/**
 * @return array<int, float>
 */
function pendingScheduleAmounts(PiggyBank $piggyBank): array
{
    return $piggyBank->scheduledSavings()
        ->where('status', 'pending')
        ->where('archived', false)
        ->orderBy('saving_number')
        ->pluck('amount')
        ->map(fn ($amount) => (float) $amount)
        ->all();
}

it('keeps a goal enlarged before #1079 when a recalculation divides the remainder exactly', function () {
    $piggyBank = recalculationPiggyBank();
    foreach (range(1, 6) as $number) {
        markInstalmentSaved($piggyBank, $number);
    }
    // An earlier recalculation grew the goal to 1,300, so 700 remains.
    $piggyBank->update(['uptodate_final_total' => 1300]);

    recalculationReplan($piggyBank, 350);
    $piggyBank->refresh();

    expect($piggyBank->current_goal)->toBe(1300.0)
        ->and($piggyBank->original_goal)->toBe(1000.0)
        ->and($piggyBank->remaining_amount)->toBe(700.0)
        ->and(pendingScheduleAmounts($piggyBank))->toBe([350.0, 350.0]);
});

it('leaves the goal alone when the first recalculation divides the remainder exactly', function () {
    $piggyBank = recalculationPiggyBank();
    foreach (range(1, 6) as $number) {
        markInstalmentSaved($piggyBank, $number);
    }

    recalculationReplan($piggyBank, 200);
    $piggyBank->refresh();

    expect($piggyBank->uptodate_final_total)->toBeNull()
        ->and($piggyBank->current_goal)->toBe(1000.0)
        ->and($piggyBank->remaining_amount)->toBe(400.0)
        ->and(pendingScheduleTotal($piggyBank))->toBe(400.0);
});

it('ends on a smaller last saving instead of growing the goal', function () {
    $piggyBank = recalculationPiggyBank();

    // 1,000 remains: three savings of 300 and a fourth of 100.
    recalculationReplan($piggyBank, 300);
    $piggyBank->refresh();

    expect($piggyBank->uptodate_final_total)->toBeNull()
        ->and($piggyBank->current_goal)->toBe(1000.0)
        ->and(pendingScheduleAmounts($piggyBank))->toBe([300.0, 300.0, 300.0, 100.0]);
});

it('folds a leftover under a quarter of the new amount into the last saving', function () {
    $piggyBank = recalculationPiggyBank();
    foreach (range(1, 6) as $number) {
        markInstalmentSaved($piggyBank, $number);
    }

    // 400 remains: three savings of 130 leave 10, under a quarter of 130, so the third is 140.
    recalculationReplan($piggyBank, 130);
    $piggyBank->refresh();

    expect($piggyBank->uptodate_final_total)->toBeNull()
        ->and($piggyBank->current_goal)->toBe(1000.0)
        ->and(pendingScheduleAmounts($piggyBank))->toBe([130.0, 130.0, 140.0]);
});

it('ends on what is left after an instalment was saved with a custom amount', function () {
    $piggyBank = recalculationPiggyBank();
    markInstalmentSaved($piggyBank, 1, 150);

    // 850 remains: two savings of 300 and a third of 250.
    recalculationReplan($piggyBank, 300);
    $piggyBank->refresh();

    expect($piggyBank->current_goal)->toBe(1000.0)
        ->and($piggyBank->remaining_amount)->toBe(850.0)
        ->and(pendingScheduleAmounts($piggyBank))->toBe([300.0, 300.0, 250.0]);
});

it('ends on what is left after a manual withdrawal', function () {
    $piggyBank = recalculationPiggyBank();
    foreach (range(1, 6) as $number) {
        markInstalmentSaved($piggyBank, $number);
    }
    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'type' => 'manual_withdraw',
        'amount' => -100,
    ]);

    // 500 remains: one saving of 300 and a second of 200.
    recalculationReplan($piggyBank, 300);
    $piggyBank->refresh();

    expect($piggyBank->current_goal)->toBe(1000.0)
        ->and($piggyBank->remaining_amount)->toBe(500.0)
        ->and(pendingScheduleAmounts($piggyBank))->toBe([300.0, 200.0]);
});

it('does not grow the goal by a float rounding error when the last saving has cents', function () {
    $piggyBank = recalculationPiggyBank();
    markInstalmentSaved($piggyBank, 1, 99.9);

    // 900.10 remains: two savings of 300 and a third of 300.10.
    recalculationReplan($piggyBank, 300);
    $piggyBank->refresh();

    expect($piggyBank->uptodate_final_total)->toBeNull()
        ->and($piggyBank->current_goal)->toBe(1000.0)
        ->and(pendingScheduleAmounts($piggyBank))->toBe([300.0, 300.0, 300.1]);
});

it('refuses to recalculate a piggy bank that is not active, through the route', function (string $status) {
    $piggyBank = recalculationPiggyBank();
    $piggyBank->update(['status' => $status]);

    test()->actingAs($piggyBank->user)
        ->postJson('/en/piggy-banks/'.$piggyBank->id.'/replan', ['mode' => 'amount', 'value' => '50', 'fingerprint' => str_repeat('a', 64)])
        ->assertStatus(422)
        ->assertExactJson(['error' => __('piggy_bank_not_active')]);

    expect($piggyBank->scheduledSavings()->where('archived', true)->count())->toBe(0)
        ->and($piggyBank->scheduledSavings()->where('amount', 50)->count())->toBe(0);
})->with(['paused', 'done', 'cancelled']);

it('renders both schedule settings sections locked, with ids the status handlers find, when the piggy bank is paused', function () {
    $piggyBank = recalculationPiggyBank();
    $piggyBank->update(['status' => 'paused']);

    $html = test()->actingAs($piggyBank->user)->get('/en/piggy-banks/'.$piggyBank->id)->assertOk()->getContent();

    expect($html)->toMatch('/id="recalculate-section" class="[^"]*opacity-50/')
        ->and($html)->toMatch('/id="toggle-recalculate"[^>]*disabled/s')
        ->and($html)->toMatch('/id="replan-value"[^>]*\sdisabled/s')
        ->and($html)->toMatch('/id="recalculate-collapsible" class="hidden/');
});

/**
 * Change the amount per saving the way "Change Your Plan" does (#573): the plan is worked
 * out first, then stored with its fingerprint.
 */
function recalculationReplan(PiggyBank $piggyBank, int $amount): void
{
    $service = app(ScheduleRecalculationService::class);

    $service->apply($piggyBank, ReplanMode::Amount, (string) $amount, $service->plan($piggyBank, ReplanMode::Amount, (string) $amount)->fingerprint());
}

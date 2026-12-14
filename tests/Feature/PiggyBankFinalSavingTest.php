<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/**
 * Guards #629: PiggyBank::finalSaving() is the pending, non-archived saving with the latest
 * due date, the saving whose date is the date the saver reaches the goal, and the card shows
 * that date.
 *
 * The card and the financial summary used to take that date from the highest saving_number.
 * Numbers and dates drift apart in three reachable ways, each driven here through the real
 * endpoints: ticking a later saving ahead of time, pausing and resuming after that, and
 * unticking a saving that was ticked ahead of a recalculation.
 */
afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A monthly scheduled piggy bank of €100 savings, one per date, numbered in date order.
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @param  array<int, string>  $dates
 */
function finalSavingPiggyBank(User $user, array $dates, string $status = 'active'): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $user->id,
        'type' => 'scheduled',
        'status' => $status,
        'currency' => 'EUR',
        'selected_frequency' => 'months',
        'starting_amount' => 0,
        'final_total' => 100 * count($dates),
    ]);

    foreach (array_values($dates) as $offset => $date) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => ScheduledSaving::STATUS_PENDING,
            'amount' => 100.00,
            'archived' => false,
        ]);
    }

    return $piggyBank;
}

function finalSavingSetStatus(User $user, PiggyBank $piggyBank, int $number, string $status): void
{
    $saving = $piggyBank->scheduledSavings()->where('saving_number', $number)->firstOrFail();

    actingAs($user)
        ->patchJson("/en/scheduled-savings/{$saving->id}", [
            'piggy_bank_id' => $piggyBank->id,
            'status' => $status,
            'amount' => 100,
        ])
        ->assertOk();
}

/**
 * Changes the amount per saving through "Change Your Plan" (#573): the preview, then the
 * write with the preview's fingerprint.
 */
function finalSavingRecalculate(User $user, PiggyBank $piggyBank, int $newPeriodicAmount): void
{
    $body = ['mode' => 'amount', 'value' => (string) $newPeriodicAmount];
    $body['fingerprint'] = actingAs($user)->postJson("/en/piggy-banks/{$piggyBank->id}/replan/preview", $body)->assertOk()->json('fingerprint');

    actingAs($user)
        ->postJson("/en/piggy-banks/{$piggyBank->id}/replan", $body)
        ->assertOk()
        ->assertJsonPath('redirect', localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]));
}

/**
 * Savings 5 and 6 ticked ahead of time: #4 on 26 Dec 2026 ends the plan, #6 is due 26 Feb 2027.
 */
function finalSavingTickedAhead(User $user): PiggyBank
{
    Carbon::setTestNow('2026-09-25');
    $piggyBank = finalSavingPiggyBank($user, [
        '2026-09-26', '2026-10-26', '2026-11-26', '2026-12-26', '2027-01-26', '2027-02-26',
    ]);

    finalSavingSetStatus($user, $piggyBank, 5, 'saved');
    finalSavingSetStatus($user, $piggyBank, 6, 'saved');

    return $piggyBank;
}

/**
 * Savings 5 and 6 ticked ahead, then a pause and a resume on 23 Sep 2026: the resume moves
 * only #1 to #4, past the paid October and November, so #4 on 23 Mar 2027 ends the plan
 * while #6 stays on 23 Nov 2026.
 */
function finalSavingResumedAfterTickingAhead(User $user): PiggyBank
{
    Carbon::setTestNow('2026-06-01');
    $piggyBank = finalSavingPiggyBank($user, [
        '2026-06-23', '2026-07-23', '2026-08-23', '2026-09-23', '2026-10-23', '2026-11-23',
    ]);

    finalSavingSetStatus($user, $piggyBank, 5, 'saved');
    finalSavingSetStatus($user, $piggyBank, 6, 'saved');
    actingAs($user)->patch("/en/piggy-banks/{$piggyBank->id}/pause")->assertOk();

    Carbon::setTestNow('2026-09-23');
    actingAs($user)->patch("/en/piggy-banks/{$piggyBank->id}/resume")->assertOk();

    return $piggyBank;
}

/**
 * Saving 1 ticked, then a recalculation to €200: the €500 left becomes #7 to #9 on the
 * saver's 23rd after today, and #9 on 23 Dec 2026 is both the highest number and the final
 * saving.
 */
function finalSavingRecalculated(User $user): PiggyBank
{
    Carbon::setTestNow('2026-09-23');
    $piggyBank = finalSavingPiggyBank($user, [
        '2026-09-23', '2026-10-23', '2026-11-23', '2026-12-23', '2027-01-23', '2027-02-23',
    ]);

    finalSavingSetStatus($user, $piggyBank, 1, 'saved');
    finalSavingRecalculate($user, $piggyBank, 200);

    return $piggyBank;
}

/**
 * Savings 1 and 4 ticked, a recalculation to €200 creates #7 and #8 (23 Oct and 23 Nov 2026,
 * December being paid), then #4 is unticked: it returns to pending on 23 Dec 2026 and ends
 * the plan.
 */
function finalSavingUntickedAfterRecalculation(User $user): PiggyBank
{
    Carbon::setTestNow('2026-09-23');
    $piggyBank = finalSavingPiggyBank($user, [
        '2026-09-23', '2026-10-23', '2026-11-23', '2026-12-23', '2027-01-23', '2027-02-23',
    ]);

    finalSavingSetStatus($user, $piggyBank, 1, 'saved');
    finalSavingSetStatus($user, $piggyBank, 4, 'saved');
    finalSavingRecalculate($user, $piggyBank, 200);
    finalSavingSetStatus($user, $piggyBank, 4, 'pending');

    return $piggyBank;
}

/**
 * Each scenario with its final saving and the date the highest-numbered row carries, which
 * is what the card and the summary printed before #629 (null where the two agree).
 */
dataset('final saving scenarios', [
    'ticked ahead' => ['finalSavingTickedAhead', 4, '2026-12-26', '26 December 2026', '26 February 2027'],
    'resumed after ticking ahead' => ['finalSavingResumedAfterTickingAhead', 4, '2027-03-23', '23 March 2027', '23 November 2026'],
    'recalculated' => ['finalSavingRecalculated', 9, '2026-12-23', '23 December 2026', null],
    'unticked after a recalculation' => ['finalSavingUntickedAfterRecalculation', 4, '2026-12-23', '23 December 2026', '23 November 2026'],
]);

it('returns the last saving of an ordinary schedule', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = finalSavingPiggyBank($user, ['2026-10-23', '2026-11-23', '2026-12-23']);

    expect($piggyBank->finalSaving()->saving_number)->toBe(3);
});

it('returns the pending saving due last', function (string $scenario, int $number, string $date) {
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = $scenario($user);

    $finalSaving = $piggyBank->finalSaving();

    expect($finalSaving->saving_number)->toBe($number)
        ->and($finalSaving->saving_date->toDateString())->toBe($date);
})->with('final saving scenarios');

it('ignores a later-dated saving that is not pending', function (array $attributes) {
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = finalSavingPiggyBank($user, ['2026-10-23', '2026-11-23', '2026-12-23']);

    ScheduledSaving::factory()->create(array_merge([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 4,
        'saving_date' => '2027-06-23',
        'amount' => 100.00,
    ], $attributes));

    expect($piggyBank->finalSaving()->saving_number)->toBe(3);
})->with([
    'saved' => [['status' => ScheduledSaving::STATUS_SAVED, 'archived' => false]],
    'skipped' => [['status' => ScheduledSaving::STATUS_SKIPPED, 'archived' => false]],
    'archived' => [['status' => ScheduledSaving::STATUS_PENDING, 'archived' => true]],
]);

it('returns null when no saving is pending', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = finalSavingPiggyBank($user, ['2026-10-23', '2026-11-23']);
    $piggyBank->scheduledSavings()->update(['status' => ScheduledSaving::STATUS_SAVED]);

    expect($piggyBank->finalSaving())->toBeNull();
});

it('shows the final saving\'s date on the card', function (string $scenario, int $number, string $date, string $finalDate, ?string $highestNumberDate) {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $scenario($user);

    $response = actingAs($user)
        ->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('Date you will reach your goal')
        ->assertSee($finalDate);

    if ($highestNumberDate !== null) {
        $response->assertDontSee($highestNumberDate);
    }
})->with('final saving scenarios');

it('shows no reach date on the card when no saving is pending', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = finalSavingPiggyBank($user, ['2026-10-23', '2026-11-23']);
    $piggyBank->scheduledSavings()->update(['status' => ScheduledSaving::STATUS_SAVED]);

    actingAs($user)
        ->get('/en/piggy-banks')
        ->assertOk()
        ->assertDontSee('Date you will reach your goal')
        ->assertDontSee('23 November 2026');
});

it('shows no reach date on the card of a done piggy bank without a completion date', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    finalSavingPiggyBank($user, ['2026-10-23', '2026-11-23'], 'done');

    actingAs($user)
        ->get('/en/piggy-banks')
        ->assertOk()
        ->assertDontSee('Date you will reach your goal')
        ->assertDontSee('23 November 2026');
});

it('shows the final saving\'s date in the financial summary', function (string $scenario, int $number, string $date, string $finalDate, ?string $highestNumberDate) {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = $scenario($user);

    $response = actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}/financial-summary")
        ->assertOk()
        ->assertSeeInOrder(['Date you will reach your goal', $finalDate]);

    if ($highestNumberDate !== null) {
        $response->assertDontSee($highestNumberDate);
    }
})->with('final saving scenarios');

it('shows a dash for the reach date in the financial summary when no saving is pending', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = finalSavingPiggyBank($user, ['2026-10-23', '2026-11-23']);
    $piggyBank->scheduledSavings()->update(['status' => ScheduledSaving::STATUS_SAVED]);

    $html = actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}/financial-summary")
        ->assertOk()
        ->assertDontSee('23 November 2026')
        ->getContent();

    expect(preg_match('/Date you will reach your goal<\/h3>\s*<p[^>]*>\s*-\s*<\/p>/', $html))->toBe(1);
});

it('says when the last saving was due once the final saving date has passed (#1040)', function (string $cardPath, string $locale, string $sentence, string $promise) {
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul', 'language' => $locale]);
    $piggyBank = finalSavingPiggyBank($user, ['2026-10-23', '2026-11-23']);
    Carbon::setTestNow('2026-11-24 12:00:00');

    actingAs($user)
        ->get($cardPath)
        ->assertOk()
        ->assertSee($sentence, false)
        ->assertDontSee($promise);

    actingAs($user)
        ->get(route("localized.piggy-banks.financial-summary.{$locale}", ['locale' => $locale, 'piggy_id' => $piggyBank->id]))
        ->assertOk()
        ->assertSee($sentence, false)
        ->assertDontSee($promise);
})->with([
    'en' => ['/en/piggy-banks', 'en', 'Your last saving was due on <strong>23 November 2026</strong>.', 'Date you will reach your goal'],
    'tr' => ['/tr/kumbaralarim', 'tr', 'Son birikimin <strong>23 Kasım 2026</strong> tarihindeydi.', 'Hedefine ulaşacağın tarih'],
    'fr' => ['/fr/mes-tirelires', 'fr', 'Votre dernier versement était dû le <strong>23 novembre 2026</strong>.', "Date d'atteinte de l'objectif d'épargne"],
]);

it('keeps the reach date label on the day of the final saving, in the owner\'s timezone', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = finalSavingPiggyBank($user, ['2026-10-23', '2026-11-23']);
    Carbon::setTestNow('2026-11-23 20:30:00');

    expect($piggyBank->finalSavingDatePassed())->toBeFalse();

    actingAs($user)
        ->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('Date you will reach your goal')
        ->assertDontSee('Your last saving was due on');

    Carbon::setTestNow('2026-11-23 21:30:00');

    expect($piggyBank->fresh()->finalSavingDatePassed())->toBeTrue();
});

it('keeps the planned date label on a paused piggy bank whose date has passed', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = finalSavingPiggyBank($user, ['2026-10-23', '2026-11-23'], 'paused');
    Carbon::setTestNow('2026-11-24 12:00:00');

    actingAs($user)
        ->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('Planned date to reach your goal')
        ->assertDontSee('Your last saving was due on');

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}/financial-summary")
        ->assertOk()
        ->assertSee('Planned date to reach your goal')
        ->assertDontSee('Your last saving was due on');
});

it('has no passed final date when no saving is pending', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = finalSavingPiggyBank($user, ['2026-10-23', '2026-11-23']);
    $piggyBank->scheduledSavings()->update(['status' => ScheduledSaving::STATUS_SAVED]);
    Carbon::setTestNow('2026-11-24 12:00:00');

    expect($piggyBank->finalSavingDatePassed())->toBeFalse();
});

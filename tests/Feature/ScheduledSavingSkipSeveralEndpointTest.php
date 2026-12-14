<?php

use App\Enums\GoalChangeReason;
use App\Enums\PiggyBankEventType;
use App\Models\PiggyBank;
use App\Models\PiggyBankEvent;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * The Skip dialog's preview endpoint and the endpoint that skips one saving or several (#1048).
 * "Today" is 11 November 2026 throughout.
 */
beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-11-11 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * An active scheduled EUR piggy bank of daily €50.00 savings with a goal equal to their sum.
 *
 * Created on 1 July 2026 unless stated, so no saving is dated the creation day (#1033).
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: User, 1: PiggyBank, 2: array<int, ScheduledSaving>}
 */
function skipSeveralPiggyBank(string $firstDate, int $count, array $attributes = []): array
{
    $owner = User::factory()->create(['timezone' => 'UTC']);

    $piggyBank = PiggyBank::factory()->for($owner)->create(array_merge([
        'type' => 'scheduled',
        'status' => 'active',
        'selected_frequency' => 'days',
        'currency' => 'EUR',
        'starting_amount' => null,
        'final_total' => $count * 50,
        'uptodate_final_total' => null,
        'created_at' => '2026-07-01 12:00:00',
    ], $attributes));

    $savings = [];
    for ($number = 1; $number <= $count; $number++) {
        $savings[$number] = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $number,
            'saving_date' => Carbon::parse($firstDate)->addDays($number - 1)->toDateString(),
            'status' => 'pending',
            'amount' => '50.00',
            'archived' => false,
        ]);
    }

    return [$owner, $piggyBank, $savings];
}

/**
 * @param  array<string, mixed>  $body
 */
function skipSeveralPost(User $user, PiggyBank $piggyBank, array $body, bool $preview = false): TestResponse
{
    $path = $preview ? 'skip-savings/preview' : 'skip-savings';

    return actingAs($user)->postJson("/en/piggy-banks/{$piggyBank->id}/{$path}", $body);
}

/**
 * Mark a saving as saved with money in the ledger, as the tick does.
 */
function skipSeveralTick(PiggyBank $piggyBank, ScheduledSaving $saving): void
{
    $saving->update(['status' => 'saved']);
    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'scheduled_saving_id' => $saving->id,
        'type' => 'scheduled_add',
        'amount' => $saving->amount,
    ]);
}

it('previews the dialog for the tapped saving alone', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-08', 12);

    skipSeveralPost($owner, $piggyBank, ['anchor_id' => $savings[1]->id, 'saving_ids' => [$savings[1]->id]], preview: true)
        ->assertOk()
        ->assertJsonPath('ids', [$savings[1]->id])
        ->assertJsonPath('anchor_id', $savings[1]->id)
        ->assertJsonPath('title', 'Skip saving 1?')
        ->assertJsonPath('amount', '€50.00')
        ->assertJsonPath('confirm', 'Yes, skip')
        ->assertJsonPath('scope.mode', 'one')
        ->assertJsonPath('scope.all_label', 'All 4 due')
        ->assertJsonPath('options.0.value', 'spread')
        ->assertJsonPath('options.0.detail.sentence', '8 savings go up by €6.00 or €7.00.')
        ->assertJsonPath('options.0.ends', 'Ends 19 November 2026')
        ->assertJsonPath('options.1.goal', 'New goal €550.00')
        ->assertJsonPath('list', null);
});

it('previews a picked set with the list when asked', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-08', 12);

    skipSeveralPost($owner, $piggyBank, [
        'anchor_id' => $savings[2]->id,
        'saving_ids' => [$savings[3]->id, $savings[2]->id],
        'with_list' => true,
    ], preview: true)
        ->assertOk()
        ->assertJsonPath('ids', [$savings[2]->id, $savings[3]->id])
        ->assertJsonPath('title', 'Skip 2 savings?')
        ->assertJsonPath('amount', '€100.00')
        ->assertJsonPath('scope.mode', 'custom')
        ->assertJsonPath('scope.chosen', '2 of 4 chosen')
        ->assertJsonCount(4, 'list')
        ->assertJsonPath('list.0', ['id' => $savings[1]->id, 'label' => '1 · 8 November 2026', 'amount' => '€50.00', 'picked' => false, 'fixed' => false, 'addable' => true])
        ->assertJsonPath('list.1.fixed', true)
        ->assertJsonPath('list.2.picked', true);
});

it('previews every due saving, counting the pages past the first 50 rows', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-09-13', 65);

    $response = skipSeveralPost($owner, $piggyBank, ['anchor_id' => $savings[1]->id, 'all_due' => true], preview: true)
        ->assertOk()
        ->assertJsonPath('title', 'Skip 60 savings?')
        ->assertJsonPath('amount', '€3,000.00')
        ->assertJsonPath('confirm', 'Yes, skip 60 savings')
        ->assertJsonPath('scope.mode', 'all')
        ->assertJsonPath('scope.all_label', 'All 60 due')
        ->assertJsonPath('options.0.detail.sentence', '5 savings go up by €600.00.');

    expect($response->json('ids'))->toHaveCount(60)
        ->and($response->json('ids.59'))->toBe($savings[60]->id);
});

it('leaves a saving dated the creation day out of "all due"', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-09', 5, ['created_at' => '2026-11-11 08:00:00']);

    skipSeveralPost($owner, $piggyBank, ['anchor_id' => $savings[1]->id, 'all_due' => true], preview: true)
        ->assertOk()
        ->assertJsonPath('ids', [$savings[1]->id, $savings[2]->id])
        ->assertJsonPath('scope.all_label', 'All 2 due');
});

it('refuses a preview that cannot be skipped together with a 422', function (Closure $body) {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-08', 12);
    [, , $foreign] = skipSeveralPiggyBank('2026-11-08', 2);
    $savings[2]->update(['status' => 'saved']);

    skipSeveralPost($owner, $piggyBank, $body($savings, $foreign), preview: true)
        ->assertUnprocessable()
        ->assertExactJson(['error' => "This saving can't be skipped now."]);
})->with([
    'another piggy bank\'s saving' => [fn ($savings, $foreign) => ['anchor_id' => $savings[1]->id, 'saving_ids' => [$savings[1]->id, $foreign[1]->id]]],
    'a saving not yet due' => [fn ($savings) => ['anchor_id' => $savings[1]->id, 'saving_ids' => [$savings[1]->id, $savings[5]->id]]],
    'a saved saving' => [fn ($savings) => ['anchor_id' => $savings[1]->id, 'saving_ids' => [$savings[1]->id, $savings[2]->id]]],
    'an anchor outside the ids' => [fn ($savings) => ['anchor_id' => $savings[1]->id, 'saving_ids' => [$savings[3]->id]]],
    'all due from an anchor that is not due' => [fn ($savings) => ['anchor_id' => $savings[5]->id, 'all_due' => true]],
]);

it('refuses a creation-day saving in a preview', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-09', 5, ['created_at' => '2026-11-11 08:00:00']);

    skipSeveralPost($owner, $piggyBank, ['anchor_id' => $savings[1]->id, 'saving_ids' => [$savings[1]->id, $savings[3]->id]], preview: true)
        ->assertUnprocessable()
        ->assertExactJson(['error' => "This saving can't be skipped now."]);
});

it('refuses "all due" when skipping them all would leave a goal of 0', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-05', 3);

    skipSeveralPost($owner, $piggyBank, ['anchor_id' => $savings[1]->id, 'all_due' => true], preview: true)
        ->assertUnprocessable();
});

it('validates the requests', function (bool $preview, Closure $body, string $field) {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-08', 12);

    skipSeveralPost($owner, $piggyBank, $body($savings), $preview)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect($savings[1]->fresh()->status)->toBe('pending');
})->with([
    'a preview with no anchor' => [true, fn ($savings) => ['saving_ids' => [$savings[1]->id]], 'anchor_id'],
    'a preview with no ids' => [true, fn ($savings) => ['anchor_id' => $savings[1]->id], 'saving_ids'],
    'a skip with no choice' => [false, fn ($savings) => ['saving_ids' => [$savings[1]->id]], 'choice'],
    'a skip with an unknown choice' => [false, fn ($savings) => ['saving_ids' => [$savings[1]->id], 'choice' => 'later'], 'choice'],
    'a skip with no ids' => [false, fn () => ['choice' => 'spread'], 'saving_ids'],
    'a skip with all_due and no ids' => [false, fn () => ['all_due' => true, 'choice' => 'spread'], 'saving_ids'],
    'a skip with the same id twice' => [false, fn ($savings) => ['saving_ids' => [$savings[1]->id, $savings[1]->id], 'choice' => 'spread'], 'saving_ids.0'],
]);

it('answers 403 on another user\'s piggy bank', function (bool $preview) {
    [, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-08', 12);

    skipSeveralPost(User::factory()->create(), $piggyBank, [
        'anchor_id' => $savings[1]->id,
        'saving_ids' => [$savings[1]->id],
        'choice' => 'spread',
    ], $preview)->assertForbidden();

    expect($savings[1]->fresh()->status)->toBe('pending');
})->with(['preview' => true, 'skip' => false]);

it('does not let a guest preview or skip', function (string $path) {
    [, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-08', 12);

    // The localized auth middleware redirects a guest to the sign-in page, JSON included
    $this->postJson("/en/piggy-banks/{$piggyBank->id}/{$path}", [
        'anchor_id' => $savings[1]->id,
        'saving_ids' => [$savings[1]->id],
        'choice' => 'spread',
    ])->assertRedirect();

    expect($savings[1]->fresh()->status)->toBe('pending');
})->with(['skip-savings/preview', 'skip-savings']);

it('skips several savings with one spread of their total', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-08', 12);

    $response = skipSeveralPost($owner, $piggyBank, [
        'saving_ids' => [$savings[1]->id, $savings[2]->id, $savings[3]->id],
        'choice' => 'spread',
    ])
        ->assertOk()
        ->assertJsonPath('status', 'skipped')
        ->assertJsonPath('piggy_bank_status', 'active')
        ->assertJsonPath('message', '3 savings skipped. Your future savings were updated.');

    $amounts = collect($savings)->map(fn (ScheduledSaving $saving) => (string) $saving->fresh()->amount);
    $events = PiggyBankEvent::where('event_type', PiggyBankEventType::SavingSkipped)->orderBy('id')->get();

    expect(collect($savings)->map(fn (ScheduledSaving $saving) => $saving->fresh()->status)->values()->all())
        ->toBe([...array_fill(0, 3, 'skipped'), ...array_fill(0, 9, 'pending')])
        ->and($amounts->values()->all())->toBe([
            '50.00', '50.00', '50.00', '50.00',
            '69.00', '69.00', '69.00', '69.00', '69.00', '69.00', '68.00', '68.00',
        ])
        ->and($response->json('increases'))->toBe([
            (string) $savings[5]->id => '€19.00',
            (string) $savings[6]->id => '€19.00',
            (string) $savings[7]->id => '€19.00',
            (string) $savings[8]->id => '€19.00',
            (string) $savings[9]->id => '€19.00',
            (string) $savings[10]->id => '€19.00',
            (string) $savings[11]->id => '€18.00',
            (string) $savings[12]->id => '€18.00',
        ])
        ->and($events->pluck('scheduled_saving_id')->all())->toBe([$savings[1]->id, $savings[2]->id, $savings[3]->id])
        ->and($events->first()->context)->toEqual(['choice' => 'spread', 'spread_over' => 8])
        ->and(PiggyBankEvent::where('event_type', PiggyBankEventType::GoalChanged)->count())->toBe(0)
        ->and((float) $piggyBank->fresh()->current_goal)->toBe(600.0);
});

it('skips one saving through the same endpoint, with the one-saving message', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-08', 12);

    skipSeveralPost($owner, $piggyBank, ['saving_ids' => [$savings[4]->id], 'choice' => 'spread'])
        ->assertOk()
        ->assertJsonPath('message', 'Saving skipped. Your future savings were updated.');

    skipSeveralPost($owner, $piggyBank, ['saving_ids' => [$savings[3]->id], 'choice' => 'lower_goal'])
        ->assertOk()
        ->assertJsonPath('message', 'Saving skipped. Your goal is now €550.00.')
        ->assertExactJson([
            'status' => 'skipped',
            'piggy_bank_status' => 'active',
            'message' => 'Saving skipped. Your goal is now €550.00.',
            'increases' => [],
        ]);
});

it('lowers the goal once for several savings', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-08', 12);

    skipSeveralPost($owner, $piggyBank, [
        'saving_ids' => [$savings[1]->id, $savings[2]->id, $savings[3]->id, $savings[4]->id],
        'choice' => 'lower_goal',
    ])
        ->assertOk()
        ->assertJsonPath('piggy_bank_status', 'active')
        ->assertJsonPath('message', '4 savings skipped. Your goal is now €400.00.');

    $goalChanged = PiggyBankEvent::where('event_type', PiggyBankEventType::GoalChanged)->sole();

    expect($goalChanged->scheduled_saving_id)->toBeNull()
        ->and($goalChanged->old_values)->toEqual(['goal' => 600])
        ->and($goalChanged->new_values)->toEqual(['goal' => 400])
        ->and($goalChanged->context)->toEqual(['reason' => GoalChangeReason::SavingSkipped->value, 'amount' => 200])
        ->and(PiggyBankEvent::where('event_type', PiggyBankEventType::SavingSkipped)->count())->toBe(4)
        ->and((string) $savings[5]->fresh()->amount)->toBe('50.00');
});

it('completes the piggy bank when the lower goal reaches the balance', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-05', 4);
    skipSeveralTick($piggyBank, $savings[1]);

    skipSeveralPost($owner, $piggyBank, [
        'saving_ids' => [$savings[2]->id, $savings[3]->id, $savings[4]->id],
        'choice' => 'lower_goal',
    ])
        ->assertOk()
        ->assertJsonPath('piggy_bank_status', 'done')
        ->assertJsonPath('message', '3 savings skipped. Your goal is now €50.00.');

    expect($piggyBank->fresh()->status)->toBe('done');
});

it('skips nothing when one picked saving was saved in the meantime', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-08', 12);
    skipSeveralTick($piggyBank, $savings[2]);

    skipSeveralPost($owner, $piggyBank, [
        'saving_ids' => [$savings[1]->id, $savings[2]->id, $savings[3]->id],
        'choice' => 'spread',
    ])
        ->assertUnprocessable()
        ->assertExactJson(['error' => "This saving can't be skipped now."]);

    expect($savings[1]->fresh()->status)->toBe('pending')
        ->and($savings[3]->fresh()->status)->toBe('pending')
        ->and((string) $savings[5]->fresh()->amount)->toBe('50.00')
        ->and(PiggyBankEvent::count())->toBe(0);
});

it('refuses a choice the picked savings do not offer', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-05', 4);
    skipSeveralTick($piggyBank, $savings[1]);

    skipSeveralPost($owner, $piggyBank, ['saving_ids' => [$savings[2]->id, $savings[3]->id], 'choice' => 'spread'])
        ->assertUnprocessable()
        ->assertExactJson(['error' => 'There are no savings left to spread this amount over.']);

    expect($savings[2]->fresh()->status)->toBe('pending');
});

it('refuses another piggy bank\'s saving in a skip', function () {
    [$owner, $piggyBank, $savings] = skipSeveralPiggyBank('2026-11-08', 12);
    [, , $foreign] = skipSeveralPiggyBank('2026-11-08', 12);

    skipSeveralPost($owner, $piggyBank, ['saving_ids' => [$savings[1]->id, $foreign[1]->id], 'choice' => 'spread'])
        ->assertUnprocessable();

    expect($savings[1]->fresh()->status)->toBe('pending')
        ->and($foreign[1]->fresh()->status)->toBe('pending');
});

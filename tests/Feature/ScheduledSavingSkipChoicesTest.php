<?php

use App\Enums\GoalChangeReason;
use App\Enums\PiggyBankEventActor;
use App\Enums\PiggyBankEventType;
use App\Enums\SkipChoice;
use App\Models\PiggyBank;
use App\Models\PiggyBankEvent;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ScheduledSavingSkipService;
use App\Services\ScheduleForecastService;
use Carbon\Carbon;

/**
 * Skip's two choices, Spread and Lower my goal, and the rule for when Skip is offered (#1034).
 * The examples are the issue's.
 */
afterEach(function () {
    Carbon::setTestNow();
});

/**
 * An active scheduled EUR piggy bank, one pending saving per date, a goal equal to their sum.
 *
 * Created on 1 July 2026 unless stated, so no saving is dated the creation day (#1033).
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @param  array<int, string>  $dates  Due dates, numbered 1..n in this order
 * @param  array<string, mixed>  $attributes
 * @return array{0: PiggyBank, 1: array<int, ScheduledSaving>}
 */
function skipChoicesPiggyBank(array $dates, string $amount, array $attributes = [], string $timezone = 'UTC'): array
{
    $user = User::factory()->create(['timezone' => $timezone]);

    $piggyBank = PiggyBank::factory()->for($user)->create(array_merge([
        'type' => 'scheduled',
        'status' => 'active',
        'selected_frequency' => 'days',
        'currency' => 'EUR',
        'starting_amount' => null,
        'final_total' => count($dates) * (float) $amount,
        'uptodate_final_total' => null,
        'created_at' => '2026-07-01 12:00:00',
    ], $attributes));

    $savings = [];
    foreach ($dates as $offset => $date) {
        $savings[$offset + 1] = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => 'pending',
            'amount' => $amount,
            'archived' => false,
        ]);
    }

    return [$piggyBank, $savings];
}

/**
 * Mark a saving as saved with money in the ledger, as the tick does.
 */
function skipChoicesTick(PiggyBank $piggyBank, ScheduledSaving $saving): void
{
    $saving->update(['status' => 'saved']);
    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'scheduled_saving_id' => $saving->id,
        'type' => 'scheduled_add',
        'amount' => $saving->amount,
    ]);
}

/**
 * @param  array<int, ScheduledSaving>  $savings
 * @return array<int, string> Fresh amounts keyed by saving number
 */
function skipChoicesAmounts(array $savings): array
{
    return collect($savings)->map(fn (ScheduledSaving $saving) => (string) $saving->fresh()->amount)->all();
}

/**
 * The choices the schedule would offer for this saving now.
 *
 * @return array<int, SkipChoice>
 */
function skipChoicesFor(PiggyBank $piggyBank, ScheduledSaving $saving): array
{
    $service = app(ScheduledSavingSkipService::class);
    $piggyBank = $piggyBank->fresh();
    $today = $service->today($piggyBank);

    return $service->choices($piggyBank, $saving->fresh(), $today, $service->notYetDueCount($piggyBank, $today));
}

const SKIP_CHOICES_EXAMPLE_1 = ['2026-11-07', '2026-11-08', '2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12'];
const SKIP_CHOICES_EXAMPLE_2 = ['2026-09-01', '2026-10-01', '2026-11-01'];
const SKIP_CHOICES_EXAMPLE_3 = ['2026-11-03', '2026-11-10', '2026-11-17', '2026-11-24', '2026-12-01'];

it('offers Spread first and Lower my goal when a saving is due after today (example 1)', function () {
    [$piggyBank, $savings] = skipChoicesPiggyBank(SKIP_CHOICES_EXAMPLE_1, '50.00');
    Carbon::setTestNow('2026-11-08 12:00:00');

    expect(skipChoicesFor($piggyBank, $savings[1]))->toBe([SkipChoice::Spread, SkipChoice::LowerGoal])
        ->and(skipChoicesFor($piggyBank, $savings[2]))->toBe([SkipChoice::Spread, SkipChoice::LowerGoal])
        ->and(skipChoicesFor($piggyBank, $savings[3]))->toBe([]);
});

it('spreads over the savings after today and keeps the goal (example 1, Spread)', function () {
    [$piggyBank, $savings] = skipChoicesPiggyBank(SKIP_CHOICES_EXAMPLE_1, '50.00');
    Carbon::setTestNow('2026-11-08 12:00:00');

    $result = app(ScheduledSavingSkipService::class)->skipSeveral($piggyBank, [$savings[1]->id], SkipChoice::Spread);

    expect($savings[1]->fresh()->status)->toBe('skipped')
        ->and(skipChoicesAmounts($savings))->toBe([
            1 => '50.00', 2 => '50.00', 3 => '63.00', 4 => '63.00', 5 => '62.00', 6 => '62.00',
        ])
        ->and($result['shares'])->toBe([
            $savings[3]->id => 1300, $savings[4]->id => 1300, $savings[5]->id => 1200, $savings[6]->id => 1200,
        ])
        ->and($piggyBank->fresh()->uptodate_final_total)->toBeNull()
        ->and(PiggyBankEvent::where('event_type', PiggyBankEventType::GoalChanged)->count())->toBe(0)
        ->and(PiggyBankEvent::where('event_type', PiggyBankEventType::SavingSkipped)->sole()->context)
        ->toBe(['choice' => 'spread', 'spread_over' => 4]);
});

it('lowers the goal and changes no other saving (example 1, Lower my goal)', function () {
    [$piggyBank, $savings] = skipChoicesPiggyBank(SKIP_CHOICES_EXAMPLE_1, '50.00');
    Carbon::setTestNow('2026-11-08 12:00:00');

    $result = app(ScheduledSavingSkipService::class)->skipSeveral($piggyBank, [$savings[1]->id], SkipChoice::LowerGoal);
    $piggyBank = $piggyBank->fresh();

    expect($savings[1]->fresh()->status)->toBe('skipped')
        ->and(skipChoicesAmounts($savings))->each->toBe('50.00')
        ->and($result['absorbing'])->toBeEmpty()
        ->and($result['shares'])->toBe([])
        ->and((float) $piggyBank->uptodate_final_total)->toBe(250.0)
        ->and((float) $piggyBank->final_total)->toBe(300.0)
        ->and($piggyBank->status)->toBe('active')
        ->and($piggyBank->transactions()->count())->toBe(0);

    $goalChanged = PiggyBankEvent::where('event_type', PiggyBankEventType::GoalChanged)->sole();

    expect($goalChanged->old_values)->toEqual(['goal' => 300])
        ->and($goalChanged->new_values)->toEqual(['goal' => 250])
        ->and($goalChanged->context)->toEqual(['reason' => GoalChangeReason::SavingSkipped->value, 'amount' => 50])
        ->and($goalChanged->scheduled_saving_id)->toBe($savings[1]->id)
        ->and(PiggyBankEvent::where('event_type', PiggyBankEventType::SavingSkipped)->sole()->context)
        ->toBe(['choice' => 'lower_goal']);
});

it('offers only Lower my goal on a due final saving and completes the goal (example 2)', function () {
    [$piggyBank, $savings] = skipChoicesPiggyBank(SKIP_CHOICES_EXAMPLE_2, '200.00', ['selected_frequency' => 'months']);
    skipChoicesTick($piggyBank, $savings[1]);
    skipChoicesTick($piggyBank, $savings[2]);
    Carbon::setTestNow('2026-11-09 12:00:00');

    expect(skipChoicesFor($piggyBank, $savings[3]))->toBe([SkipChoice::LowerGoal]);

    app(ScheduledSavingSkipService::class)->skip($savings[3], SkipChoice::LowerGoal);
    $piggyBank = $piggyBank->fresh();

    $completed = PiggyBankEvent::where('event_type', PiggyBankEventType::Completed)->sole();

    expect($piggyBank->status)->toBe('done')
        ->and($piggyBank->actual_completed_at)->not->toBeNull()
        ->and((float) $piggyBank->uptodate_final_total)->toBe(400.0)
        ->and((float) $piggyBank->final_total)->toBe(600.0)
        ->and($completed->actor_type)->toBe(PiggyBankEventActor::System)
        ->and(PiggyBankEvent::orderBy('id')->pluck('event_type')->all())->toBe([
            PiggyBankEventType::SavingSkipped,
            PiggyBankEventType::GoalChanged,
            PiggyBankEventType::Completed,
        ]);
});

it('refuses Spread with the nothing-to-spread message when no saving is due after today', function () {
    [$piggyBank, $savings] = skipChoicesPiggyBank(SKIP_CHOICES_EXAMPLE_2, '200.00', ['selected_frequency' => 'months']);
    Carbon::setTestNow('2026-11-09 12:00:00');
    app()->setLocale('en');

    expect(fn () => app(ScheduledSavingSkipService::class)->skip($savings[3], SkipChoice::Spread))
        ->toThrow(InvalidArgumentException::class, __('skip_saving_nothing_to_spread'));

    expect($savings[3]->fresh()->status)->toBe('pending')
        ->and($piggyBank->fresh()->uptodate_final_total)->toBeNull()
        ->and(PiggyBankEvent::count())->toBe(0);
});

it('leaves a short plan exactly as short under both choices (example 3)', function (SkipChoice $choice, array $expectedAmounts, float $expectedGoal) {
    [$piggyBank, $savings] = skipChoicesPiggyBank(SKIP_CHOICES_EXAMPLE_3, '100.00', ['selected_frequency' => 'weeks']);
    skipChoicesTick($piggyBank, $savings[1]);
    $piggyBank->transactions()->create(['user_id' => $piggyBank->user_id, 'type' => 'manual_withdraw', 'amount' => '-50.00']);
    Carbon::setTestNow('2026-11-10 12:00:00');
    $forecast = app(ScheduleForecastService::class);

    expect($forecast->gapMinor($piggyBank->fresh()))->toBe(5000);

    app(ScheduledSavingSkipService::class)->skip($savings[2], $choice);

    expect($forecast->gapMinor($piggyBank->fresh()))->toBe(5000)
        ->and(skipChoicesAmounts($savings))->toBe($expectedAmounts)
        ->and($piggyBank->fresh()->current_goal)->toBe($expectedGoal);
})->with([
    'Spread' => [SkipChoice::Spread, [1 => '100.00', 2 => '100.00', 3 => '134.00', 4 => '133.00', 5 => '133.00'], 500.0],
    'Lower my goal' => [SkipChoice::LowerGoal, [1 => '100.00', 2 => '100.00', 3 => '100.00', 4 => '100.00', 5 => '100.00'], 400.0],
]);

it('keeps an on-track plan on track under Lower my goal', function () {
    [$piggyBank, $savings] = skipChoicesPiggyBank(SKIP_CHOICES_EXAMPLE_1, '50.00');
    Carbon::setTestNow('2026-11-08 12:00:00');
    $forecast = app(ScheduleForecastService::class);

    expect($forecast->gapMinor($piggyBank->fresh()))->toBe(0);

    app(ScheduledSavingSkipService::class)->skip($savings[2], SkipChoice::LowerGoal);

    expect($forecast->gapMinor($piggyBank->fresh()))->toBe(0);
});

it('offers only Lower my goal on every overdue saving when nothing is due after today', function () {
    [$piggyBank, $savings] = skipChoicesPiggyBank(['2026-05-05', '2026-06-05', '2026-07-05', '2026-08-25'], '375.00', [
        'selected_frequency' => 'months',
        'created_at' => '2026-04-01 12:00:00',
    ]);
    Carbon::setTestNow('2026-11-09 12:00:00');

    foreach ($savings as $saving) {
        expect(skipChoicesFor($piggyBank, $saving))->toBe([SkipChoice::LowerGoal]);
    }
});

it('offers no Skip when lowering would leave a goal of zero', function () {
    [$piggyBank, $savings] = skipChoicesPiggyBank(SKIP_CHOICES_EXAMPLE_2, '100.00', [
        'selected_frequency' => 'months',
        'uptodate_final_total' => '100.00',
    ]);
    $savings[1]->update(['status' => 'skipped']);
    $savings[2]->update(['status' => 'skipped']);
    Carbon::setTestNow('2026-11-09 12:00:00');

    expect(skipChoicesFor($piggyBank, $savings[3]))->toBe([])
        ->and(fn () => app(ScheduledSavingSkipService::class)->skip($savings[3], SkipChoice::LowerGoal))
        ->toThrow(InvalidArgumentException::class);

    expect($savings[3]->fresh()->status)->toBe('pending')
        ->and($piggyBank->fresh()->status)->toBe('active');
});

it('offers no Skip on a piggy bank that is not active', function (string $status) {
    [$piggyBank, $savings] = skipChoicesPiggyBank(SKIP_CHOICES_EXAMPLE_1, '50.00', ['status' => $status]);
    Carbon::setTestNow('2026-11-08 12:00:00');

    expect(skipChoicesFor($piggyBank, $savings[1]))->toBe([])
        ->and(fn () => app(ScheduledSavingSkipService::class)->skip($savings[1], SkipChoice::LowerGoal))
        ->toThrow(InvalidArgumentException::class);
})->with(['paused', 'done', 'cancelled']);

it('hides Skip on a saving dated the creation day until that day ends, in the saver\'s timezone', function () {
    // 22:30 UTC on 22 November is already 23 November in Istanbul (UTC+3)
    $createdAt = Carbon::parse('2026-11-22 22:30:00', 'UTC');
    $dates = ['2026-11-23', '2026-11-24', '2026-11-25'];

    [$istanbul, $istanbulSavings] = skipChoicesPiggyBank($dates, '50.00', ['created_at' => $createdAt], 'Europe/Istanbul');
    [$utc, $utcSavings] = skipChoicesPiggyBank($dates, '50.00', ['created_at' => $createdAt], 'UTC');

    // 23 November in both zones: Istanbul's creation day, the day after UTC's
    Carbon::setTestNow(Carbon::parse('2026-11-23 12:00:00', 'UTC'));

    expect(skipChoicesFor($istanbul, $istanbulSavings[1]))->toBe([])
        ->and(fn () => app(ScheduledSavingSkipService::class)->skip($istanbulSavings[1]))
        ->toThrow(InvalidArgumentException::class)
        ->and(skipChoicesFor($utc, $utcSavings[1]))->toBe([SkipChoice::Spread, SkipChoice::LowerGoal]);

    // The next day in Istanbul, the same saving, still pending, offers Skip again
    Carbon::setTestNow(Carbon::parse('2026-11-23 21:30:00', 'UTC'));

    expect(skipChoicesFor($istanbul, $istanbulSavings[1]))->toBe([SkipChoice::Spread, SkipChoice::LowerGoal]);
});

it('offers Skip on a creation-day saving once that day has passed, and on a later saving due today', function () {
    [$piggyBank, $savings] = skipChoicesPiggyBank(['2026-11-07', '2026-11-08', '2026-11-09'], '50.00', [
        'created_at' => '2026-11-07 09:00:00',
    ]);
    Carbon::setTestNow('2026-11-08 12:00:00');

    expect(skipChoicesFor($piggyBank, $savings[2]))->toBe([SkipChoice::Spread, SkipChoice::LowerGoal])
        ->and(skipChoicesFor($piggyBank, $savings[1]))->toBe([SkipChoice::Spread, SkipChoice::LowerGoal]);
});

it('cannot skip the same saving twice', function (SkipChoice $choice) {
    [$piggyBank, $savings] = skipChoicesPiggyBank(SKIP_CHOICES_EXAMPLE_1, '50.00');
    Carbon::setTestNow('2026-11-08 12:00:00');
    $service = app(ScheduledSavingSkipService::class);

    $service->skip($savings[1], $choice);

    expect(fn () => $service->skip($savings[1]->fresh(), $choice))->toThrow(InvalidArgumentException::class)
        ->and(PiggyBankEvent::where('event_type', PiggyBankEventType::SavingSkipped)->count())->toBe(1)
        ->and($piggyBank->fresh()->current_goal)->toBe($choice === SkipChoice::LowerGoal ? 250.0 : 300.0)
        ->and(skipChoicesAmounts($savings)[3])->toBe($choice === SkipChoice::Spread ? '63.00' : '50.00');
})->with([SkipChoice::Spread, SkipChoice::LowerGoal]);

it('skips a list together, spreading or lowering by their total once', function (SkipChoice $choice, array $expectedAmounts, float $expectedGoal) {
    [$piggyBank, $savings] = skipChoicesPiggyBank(SKIP_CHOICES_EXAMPLE_1, '50.00');
    Carbon::setTestNow('2026-11-08 12:00:00');

    app(ScheduledSavingSkipService::class)->skipSeveral($piggyBank, [$savings[2]->id, $savings[1]->id], $choice);

    expect($savings[1]->fresh()->status)->toBe('skipped')
        ->and($savings[2]->fresh()->status)->toBe('skipped')
        ->and(skipChoicesAmounts($savings))->toBe($expectedAmounts)
        ->and($piggyBank->fresh()->current_goal)->toBe($expectedGoal)
        ->and(PiggyBankEvent::where('event_type', PiggyBankEventType::GoalChanged)->count())
        ->toBe($choice === SkipChoice::LowerGoal ? 1 : 0);
})->with([
    'Spread' => [SkipChoice::Spread, [1 => '50.00', 2 => '50.00', 3 => '75.00', 4 => '75.00', 5 => '75.00', 6 => '75.00'], 300.0],
    'Lower my goal' => [SkipChoice::LowerGoal, [1 => '50.00', 2 => '50.00', 3 => '50.00', 4 => '50.00', 5 => '50.00', 6 => '50.00'], 200.0],
]);

it('skips nothing when one saving in the list cannot be skipped', function () {
    [$piggyBank, $savings] = skipChoicesPiggyBank(SKIP_CHOICES_EXAMPLE_1, '50.00');
    Carbon::setTestNow('2026-11-08 12:00:00');

    expect(fn () => app(ScheduledSavingSkipService::class)->skipSeveral($piggyBank, [$savings[1]->id, $savings[3]->id], SkipChoice::LowerGoal))
        ->toThrow(InvalidArgumentException::class);

    expect($savings[1]->fresh()->status)->toBe('pending')
        ->and($piggyBank->fresh()->uptodate_final_total)->toBeNull()
        ->and(PiggyBankEvent::count())->toBe(0);
});

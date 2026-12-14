<?php

use App\Enums\StatisticsPeriod;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\StatisticsService;
use Carbon\Carbon;

/**
 * StatisticsService (#657): which ledger rows count as put in, taken out and left in closed
 * goals, and which period each lands in.
 *
 * Timestamps are written as a UTC instant converted to the app timezone, because Eloquent
 * stores a Carbon's wall clock without converting it. The app timezone is UTC in tests and in
 * production, so the conversion only matters if that ever changes.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function statsAt(string $utcInstant): string
{
    return Carbon::parse($utcInstant, 'UTC')->setTimezone(config('app.timezone'))->toDateTimeString();
}

function statsRow(PiggyBank $piggyBank, string $type, float $amount, string $utcInstant, ?ScheduledSaving $saving = null): PiggyBankTransaction
{
    return PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $piggyBank->user_id,
        'scheduled_saving_id' => $saving?->id,
        'type' => $type,
        'amount' => $amount,
        'created_at' => statsAt($utcInstant),
    ]);
}

/**
 * @return array<string, array<string, mixed>>
 */
function statsCharts(User $user, string $period = 'month', ?int $year = 2026, ?array $piggyBankIds = null): array
{
    return (new StatisticsService)->build($user, StatisticsPeriod::from($period), $year, $piggyBankIds)['charts']->keyBy('currency')->all();
}

function statsUser(string $timezone = 'UTC'): User
{
    return User::factory()->create(['timezone' => $timezone]);
}

it('keeps each currency in its own chart and never adds them together', function () {
    $user = statsUser();
    $euros = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    $dollars = PiggyBank::factory()->for($user)->active()->create(['currency' => 'USD']);
    statsRow($euros, 'manual_add', 100, '2026-03-10 10:00');
    statsRow($dollars, 'manual_add', 40, '2026-03-11 10:00');

    $charts = statsCharts($user);

    expect(array_keys($charts))->toEqualCanonicalizing(['EUR', 'USD'])
        ->and($charts['EUR']['buckets'][2]['in'])->toEqual(100)
        ->and($charts['USD']['buckets'][2]['in'])->toEqual(40)
        ->and($charts['EUR']['totals']['in'])->toEqual(100);
});

it('counts starting amounts and manual adds as put in, and withdrawals as taken out', function () {
    $user = statsUser();
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statsRow($piggyBank, 'starting_amount', 50, '2026-01-05 10:00');
    statsRow($piggyBank, 'manual_add', 25.5, '2026-01-20 10:00');
    statsRow($piggyBank, 'manual_withdraw', -10.25, '2026-02-02 10:00');

    $buckets = statsCharts($user)['EUR']['buckets'];

    expect($buckets[0]['in'])->toEqual(75.5)
        ->and($buckets[0]['out'])->toEqual(0)
        ->and($buckets[1]['out'])->toEqual(10.25);
});

it('does not count an unticked saving as money taken out', function () {
    $user = statsUser();
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    $saving = ScheduledSaving::factory()->create(['piggy_bank_id' => $piggyBank->id]);
    statsRow($piggyBank, 'scheduled_add', 50, '2026-04-03 10:00', $saving);
    statsRow($piggyBank, 'scheduled_add', -50, '2026-04-03 11:00', $saving);
    statsRow($piggyBank, 'manual_add', 5, '2026-04-04 10:00');

    $chart = statsCharts($user)['EUR'];

    expect($chart['totals']['in'])->toEqual(5)
        ->and($chart['totals']['out'])->toEqual(0);
});

it('draws no chart for a currency whose only saving was unticked', function () {
    $user = statsUser();
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    $saving = ScheduledSaving::factory()->create(['piggy_bank_id' => $piggyBank->id]);
    statsRow($piggyBank, 'scheduled_add', 50, '2026-04-03 10:00', $saving);
    statsRow($piggyBank, 'scheduled_add', -50, '2026-04-03 11:00', $saving);

    expect(statsCharts($user))->toBe([]);
});

it('takes a saving out of its month when it is unticked in a later month', function () {
    $user = statsUser();
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    $saving = ScheduledSaving::factory()->create(['piggy_bank_id' => $piggyBank->id]);
    statsRow($piggyBank, 'scheduled_add', 50, '2026-01-10 10:00', $saving);
    statsRow($piggyBank, 'scheduled_add', -50, '2026-02-10 10:00', $saving);
    statsRow($piggyBank, 'manual_add', 5, '2026-03-10 10:00');

    $buckets = statsCharts($user)['EUR']['buckets'];

    expect($buckets[0]['in'])->toEqual(0)
        ->and($buckets[1]['in'])->toEqual(0)
        ->and($buckets[1]['out'])->toEqual(0);
});

it('counts a mark, unmark and re-mark once, in the month of the last mark', function () {
    $user = statsUser();
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    $saving = ScheduledSaving::factory()->create(['piggy_bank_id' => $piggyBank->id]);
    statsRow($piggyBank, 'scheduled_add', 50, '2026-01-10 10:00', $saving);
    statsRow($piggyBank, 'scheduled_add', -50, '2026-02-10 10:00', $saving);
    statsRow($piggyBank, 'scheduled_add', 60, '2026-03-10 10:00', $saving);

    $chart = statsCharts($user)['EUR'];

    expect($chart['buckets'][0]['in'])->toEqual(0)
        ->and($chart['buckets'][2]['in'])->toEqual(60)
        ->and($chart['totals']['in'])->toEqual(60)
        ->and($chart['totals']['out'])->toEqual(0);
});

it('lets an unlinked untick from before #467 lower money put in rather than count as taken out', function () {
    $user = statsUser();
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statsRow($piggyBank, 'scheduled_add', 80, '2026-05-01 10:00');
    statsRow($piggyBank, 'scheduled_add', -30, '2026-06-01 10:00');

    $buckets = statsCharts($user)['EUR']['buckets'];

    expect($buckets[4]['in'])->toEqual(80)
        ->and($buckets[5]['in'])->toEqual(-30)
        ->and($buckets[5]['out'])->toEqual(0);
});

it('counts the Empty button as taken out and adds nothing for the goal it closes', function () {
    $user = statsUser();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create([
        'currency' => 'EUR',
        'status' => 'done',
        'actual_completed_at' => statsAt('2026-07-20 10:00'),
    ]);
    statsRow($piggyBank, 'manual_add', 120, '2026-07-01 10:00');
    statsRow($piggyBank, 'manual_withdraw', -120, '2026-07-20 10:00');

    $july = statsCharts($user)['EUR']['buckets'][6];

    expect($july['in'])->toEqual(120)
        ->and($july['out'])->toEqual(120)
        ->and($july['closed'])->toEqual(0)
        ->and($july['closed_count'])->toBe(0);
});

it('includes done and cancelled piggy banks and shows what was left in them when they closed', function () {
    $user = statsUser();
    $done = PiggyBank::factory()->for($user)->create([
        'currency' => 'EUR',
        'status' => 'done',
        'actual_completed_at' => statsAt('2026-08-14 10:00'),
    ]);
    $cancelled = PiggyBank::factory()->for($user)->create([
        'currency' => 'EUR',
        'status' => 'cancelled',
        'cancelled_at' => statsAt('2026-09-02 10:00'),
    ]);
    statsRow($done, 'manual_add', 560, '2026-07-01 10:00');
    statsRow($cancelled, 'manual_add', 90, '2026-08-01 10:00');

    $buckets = statsCharts($user)['EUR']['buckets'];

    expect($buckets[6]['in'])->toEqual(560)
        ->and($buckets[7]['in'])->toEqual(90)
        ->and($buckets[7]['closed'])->toEqual(560)
        ->and($buckets[7]['closed_count'])->toBe(1)
        ->and($buckets[8]['closed'])->toEqual(90)
        ->and($buckets[7]['out'] + $buckets[8]['out'])->toEqual(0);
});

it('leaves out a closed goal that has no closing date', function () {
    $user = statsUser();
    $cancelled = PiggyBank::factory()->for($user)->create([
        'currency' => 'EUR',
        'status' => 'cancelled',
        'cancelled_at' => null,
    ]);
    statsRow($cancelled, 'manual_add', 90, '2026-08-01 10:00');

    $chart = statsCharts($user)['EUR'];

    expect($chart['totals']['in'])->toEqual(90)
        ->and($chart['totals']['closed'])->toEqual(0);
});

it('places month boundaries in the user timezone when it is ahead of UTC', function () {
    $user = statsUser('Asia/Tokyo');
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statsRow($piggyBank, 'manual_add', 10, '2026-01-31 20:00');

    $buckets = statsCharts($user)['EUR']['buckets'];

    expect($buckets[0]['in'])->toEqual(0)
        ->and($buckets[1]['in'])->toEqual(10);
});

it('places week boundaries in the user timezone when it is ahead of UTC', function () {
    $user = statsUser('Asia/Tokyo');
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    // Sunday 11 October 20:00 UTC is Monday 12 October 05:00 in Tokyo.
    statsRow($piggyBank, 'manual_add', 10, '2026-10-11 20:00');

    $chart = statsCharts($user, 'week')['EUR'];
    $buckets = $chart['buckets'];
    $lastWeek = end($buckets);

    expect($chart['current']['in'])->toEqual(10)
        ->and($chart['previous']['in'])->toEqual(0);

    expect(count($buckets))->toBe(StatisticsService::WEEKS_SHOWN)
        ->and($lastWeek['start']->toDateString())->toBe('2026-10-12')
        ->and($lastWeek['start']->dayOfWeek)->toBe(Carbon::MONDAY)
        ->and($lastWeek['in'])->toEqual(10)
        ->and($buckets[10]['in'])->toEqual(0);
});

it('compares the current period with the previous one, moved by the test clock', function () {
    $user = statsUser();
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statsRow($piggyBank, 'manual_add', 200, '2026-09-10 10:00');
    statsRow($piggyBank, 'manual_add', 320, '2026-10-05 10:00');
    statsRow($piggyBank, 'manual_withdraw', -50, '2026-10-06 10:00');

    $chart = statsCharts($user)['EUR'];

    expect($chart['current']['in'])->toEqual(320)
        ->and($chart['current']['out'])->toEqual(50)
        ->and($chart['previous']['in'])->toEqual(200);

    Carbon::setTestNow(Carbon::parse('2026-11-03 12:00:00', 'UTC'));
    $chart = statsCharts($user)['EUR'];

    expect($chart['current']['in'])->toEqual(0)
        ->and($chart['previous']['in'])->toEqual(320);
});

it('keeps the summary on the current month while the chart shows an earlier year', function () {
    $user = statsUser();
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statsRow($piggyBank, 'manual_add', 70, '2025-04-10 10:00');
    statsRow($piggyBank, 'manual_add', 320, '2026-10-05 10:00');

    $result = (new StatisticsService)->build($user, StatisticsPeriod::Month, 2025, null);
    $chart = $result['charts']->first();

    expect($result['year'])->toBe(2025)
        ->and($result['years'])->toBe([2026, 2025])
        ->and($chart['buckets'][3]['in'])->toEqual(70)
        ->and($chart['current']['in'])->toEqual(320);
});

it('falls back to the current year for a year with no data', function () {
    $user = statsUser();
    PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);

    expect((new StatisticsService)->build($user, StatisticsPeriod::Month, 1999, null)['year'])->toBe(2026);
});

it('shows one bar per year from the first movement to now', function () {
    $user = statsUser();
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statsRow($piggyBank, 'manual_add', 15, '2024-06-01 10:00');
    statsRow($piggyBank, 'manual_add', 25, '2026-06-01 10:00');

    $buckets = statsCharts($user, 'year')['EUR']['buckets'];

    expect(array_map(fn (array $bucket) => $bucket['start']->year, $buckets))->toBe([2024, 2025, 2026])
        ->and(array_column($buckets, 'in'))->toEqual([15, 0, 25]);
});

it('counts only the chosen piggy banks and ignores ones the user does not own', function () {
    $user = statsUser();
    $chosen = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    $other = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    $stranger = PiggyBank::factory()->active()->create(['currency' => 'EUR']);
    statsRow($chosen, 'manual_add', 10, '2026-03-01 10:00');
    statsRow($other, 'manual_add', 20, '2026-03-01 10:00');
    statsRow($stranger, 'manual_add', 999, '2026-03-01 10:00');

    expect(statsCharts($user, piggyBankIds: [$chosen->id, $stranger->id])['EUR']['totals']['in'])->toEqual(10)
        ->and(statsCharts($user)['EUR']['totals']['in'])->toEqual(30);
});

it('makes put in minus taken out equal the balance over all time', function () {
    $user = statsUser();
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    $saving = ScheduledSaving::factory()->create(['piggy_bank_id' => $piggyBank->id]);
    statsRow($piggyBank, 'starting_amount', 100.10, '2025-02-01 10:00');
    statsRow($piggyBank, 'scheduled_add', 33.33, '2025-03-01 10:00', $saving);
    statsRow($piggyBank, 'scheduled_add', -33.33, '2025-04-01 10:00', $saving);
    statsRow($piggyBank, 'scheduled_add', 40.07, '2025-05-01 10:00', $saving);
    statsRow($piggyBank, 'scheduled_add', -5.01, '2025-06-01 10:00');
    statsRow($piggyBank, 'manual_add', 0.29, '2026-01-01 10:00');
    statsRow($piggyBank, 'manual_withdraw', -12.34, '2026-02-01 10:00');

    $totals = statsCharts($user, 'year')['EUR']['totals'];

    expect(round($totals['in'] - $totals['out'], 2))->toEqual(round($piggyBank->fresh()->balance, 2));
});

it('builds the guest example as one USD chart whose figures add up', function (string $period) {
    $chart = (new StatisticsService)->example(StatisticsPeriod::from($period))['charts']->sole();

    $sum = fn (string $key) => array_sum(array_column($chart['buckets'], $key));

    expect($chart['currency'])->toBe('USD')
        ->and($chart['totals']['in'])->toEqual($sum('in'))
        ->and($chart['totals']['out'])->toEqual($sum('out'))
        ->and($chart['totals']['net'])->toEqual($chart['totals']['in'] - $chart['totals']['out'])
        ->and($chart['totals']['in'])->toBeGreaterThan(0);
})->with(['week', 'month', 'year']);

it('never places an example movement in the future', function () {
    $buckets = (new StatisticsService)->example(StatisticsPeriod::Month)['charts']->sole()['buckets'];

    expect(collect($buckets)->filter(fn (array $bucket) => $bucket['start']->gt(now()))->sum('in'))->toEqual(0);
});

it('puts example money in the current and the previous period of every view', function (string $period) {
    $chart = (new StatisticsService)->example(StatisticsPeriod::from($period))['charts']->sole();

    expect($chart['current']['in'])->toBeGreaterThan(0)
        ->and($chart['previous']['in'])->toBeGreaterThan(0);
})->with(['week', 'month', 'year']);

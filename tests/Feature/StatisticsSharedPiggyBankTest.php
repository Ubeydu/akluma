<?php

use App\Enums\StatisticsPeriod;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;
use App\Services\StatisticsService;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/*
 * Statistics with shared piggy banks (#576, Decision 4). A user's figures are the rows they
 * made, in piggy banks they own, have joined or have moved money in. Left in closed goals
 * counts only piggy banks the user owns that were never shared. For a user who never shared,
 * this is every row of their own piggy banks, as before.
 */

beforeEach(fn () => Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC')));
afterEach(fn () => Carbon::setTestNow());

function sharedStatsRow(PiggyBank $piggyBank, ?User $maker, string $type, float $amount, string $utcInstant): void
{
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $maker?->id,
        'type' => $type,
        'amount' => $amount,
        'created_at' => Carbon::parse($utcInstant, 'UTC')->setTimezone(config('app.timezone'))->toDateTimeString(),
    ]);
}

/**
 * @return array<string, array<string, mixed>>
 */
function sharedStatsCharts(User $user): array
{
    return (new StatisticsService)->build($user, StatisticsPeriod::Month, 2026, null)['charts']->keyBy('currency')->all();
}

/**
 * Ayşe owns a shared EUR piggy bank: 300 in (March). Can, a member, puts in 200 (April) and
 * takes out 350 (May). Deniz put in 40 (March) and left. A deleted account put in 50.
 *
 * @return array{0: User, 1: User, 2: User, 3: PiggyBank}
 */
function sharedStatsSetup(): array
{
    $owner = User::factory()->create(['timezone' => 'UTC']);
    $member = User::factory()->create(['timezone' => 'UTC']);
    $leaver = User::factory()->create(['timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['currency' => 'EUR']);

    sharedStatsRow($piggyBank, $owner, 'manual_add', 300, '2026-03-10 10:00');
    sharedStatsRow($piggyBank, $leaver, 'manual_add', 40, '2026-03-12 10:00');
    sharedStatsRow($piggyBank, $member, 'manual_add', 200, '2026-04-10 10:00');
    sharedStatsRow($piggyBank, null, 'manual_add', 50, '2026-04-12 10:00');
    sharedStatsRow($piggyBank, $member, 'manual_withdraw', -350, '2026-05-10 10:00');

    return [$owner, $member, $leaver, $piggyBank];
}

it('counts only the money each person moved themselves', function () {
    [$owner, $member, $leaver] = sharedStatsSetup();

    $ownerTotals = sharedStatsCharts($owner)['EUR']['totals'];
    $memberTotals = sharedStatsCharts($member)['EUR']['totals'];
    $leaverTotals = sharedStatsCharts($leaver)['EUR']['totals'];

    expect($ownerTotals['in'])->toEqual(300)->and($ownerTotals['out'])->toEqual(0)
        ->and($memberTotals['in'])->toEqual(200)->and($memberTotals['out'])->toEqual(350)
        ->and($memberTotals['net'])->toEqual(-150)
        ->and($leaverTotals['in'])->toEqual(40);
});

it('places each person\'s money in the month they moved it', function () {
    [, $member] = sharedStatsSetup();

    $buckets = sharedStatsCharts($member)['EUR']['buckets'];

    expect($buckets[2]['in'])->toEqual(0)
        ->and($buckets[3]['in'])->toEqual(200)
        ->and($buckets[4]['out'])->toEqual(350);
});

it('adds no closed goal for a shared piggy bank, for anyone, and still adds one for a piggy bank never shared', function () {
    $owner = User::factory()->create(['timezone' => 'UTC']);
    $member = User::factory()->create(['timezone' => 'UTC']);
    $shared = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)
        ->create(['currency' => 'EUR', 'status' => 'done', 'actual_completed_at' => Carbon::parse('2026-06-01 10:00', 'UTC')]);
    $alone = PiggyBank::factory()->for($owner)->classic()
        ->create(['currency' => 'EUR', 'status' => 'done', 'actual_completed_at' => Carbon::parse('2026-07-01 10:00', 'UTC')]);
    sharedStatsRow($shared, $owner, 'manual_add', 100, '2026-05-01 10:00');
    sharedStatsRow($shared, $member, 'manual_add', 20, '2026-05-02 10:00');
    sharedStatsRow($alone, $owner, 'manual_add', 70, '2026-06-15 10:00');

    expect(sharedStatsCharts($owner)['EUR']['totals'])->toMatchArray(['closed' => 70.0, 'closed_count' => 1])
        ->and(sharedStatsCharts($member)['EUR']['totals'])->toMatchArray(['closed' => 0.0, 'closed_count' => 0]);
});

it('keeps a closed goal out after every member has left', function () {
    $owner = User::factory()->create(['timezone' => 'UTC']);
    $member = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)
        ->create(['currency' => 'EUR', 'status' => 'done', 'actual_completed_at' => Carbon::parse('2026-06-01 10:00', 'UTC')]);
    sharedStatsRow($piggyBank, $owner, 'manual_add', 100, '2026-05-01 10:00');
    $piggyBank->members()->detach();

    expect(sharedStatsCharts($owner)['EUR']['totals']['closed_count'])->toBe(0);
});

it('keeps an old owner\'s money in their figures after the piggy bank passed to a member', function () {
    $owner = User::factory()->create(['timezone' => 'UTC']);
    $member = User::factory()->create(['timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['currency' => 'EUR']);
    sharedStatsRow($piggyBank, $owner, 'manual_add', 60, '2026-05-01 10:00');
    sharedStatsRow($piggyBank, $member, 'manual_add', 5, '2026-05-02 10:00');

    actingAs($owner)->post("/en/piggy-banks/$piggyBank->id/leave");

    expect(sharedStatsCharts($owner)['EUR']['totals']['in'])->toEqual(60)
        ->and(sharedStatsCharts($member)['EUR']['totals']['in'])->toEqual(5);
});

it('gives a user who never shared every row of their own piggy banks, as before', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($user)->classic()
        ->create(['currency' => 'EUR', 'status' => 'done', 'actual_completed_at' => Carbon::parse('2026-06-01 10:00', 'UTC')]);
    sharedStatsRow($piggyBank, $user, 'starting_amount', 50, '2026-01-05 10:00');
    sharedStatsRow($piggyBank, $user, 'manual_add', 25, '2026-02-05 10:00');
    sharedStatsRow($piggyBank, $user, 'manual_withdraw', -10, '2026-03-05 10:00');

    expect(sharedStatsCharts($user)['EUR']['totals'])
        ->toMatchArray(['in' => 75.0, 'out' => 10.0, 'net' => 65.0, 'closed' => 65.0, 'closed_count' => 1]);
});

it('lists joined and left piggy banks in the filter, and shows charts to someone who owns none', function () {
    app()->setLocale('en');
    [, $member, $leaver, $piggyBank] = sharedStatsSetup();
    $piggyBank->update(['name' => 'Rome trip']);

    actingAs($member)->get('/en/statistics')
        ->assertOk()
        ->assertViewHas('hasNoPiggyBanks', false)
        ->assertViewHas('piggyBankCount', 1)
        ->assertSee('Rome trip');

    actingAs($leaver)->get('/en/statistics')
        ->assertOk()
        ->assertViewHas('hasNoPiggyBanks', false)
        ->assertSee('Rome trip');
});

it('still shows the empty state to a user with no piggy bank of any kind', function () {
    actingAs(User::factory()->create())->get('/en/statistics')
        ->assertOk()
        ->assertViewHas('hasNoPiggyBanks', true);
});

it('saves a filter over the joined piggy banks too', function () {
    [, $member, , $piggyBank] = sharedStatsSetup();
    $own = PiggyBank::factory()->for($member)->classic()->create(['currency' => 'EUR']);

    actingAs($member)->patch('/en/statistics/preferences', ['period' => 'month', 'piggy_banks' => [$own->id]]);

    expect($member->fresh()->statistics_hidden_piggy_banks)->toBe([$piggyBank->id]);
});

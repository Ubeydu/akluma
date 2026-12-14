<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ScheduledSavingMarkService;
use Carbon\Carbon;

/**
 * Which pending savings Add Money pays, oldest first (#847).
 *
 * The example from the issue: five monthly savings, Nr 1 saved with $150, Nr 2 skipped, so
 * Nr 3 to 5 grew to $267, $267 and $266, and today is 19 October 2026, so Nr 3 is overdue.
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @return array{0: PiggyBank, 1: array<int, ScheduledSaving>}
 */
function allocationPiggyBank(): array
{
    $owner = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $owner->id,
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'status' => 'active',
        'currency' => 'USD',
        'starting_amount' => 0,
        'final_total' => 1000,
    ]);

    $rows = [
        1 => ['2026-07-20', 200, 'saved'],
        2 => ['2026-08-20', 200, 'skipped'],
        3 => ['2026-09-20', 267, 'pending'],
        4 => ['2026-10-20', 267, 'pending'],
        5 => ['2026-11-20', 266, 'pending'],
    ];

    $savings = [];
    foreach ($rows as $number => [$date, $amount, $savingStatus]) {
        $savings[$number] = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $number,
            'saving_date' => $date,
            'amount' => $amount,
            'status' => $savingStatus,
            'saved_amount' => $number === 1 ? 150 : null,
        ]);
    }

    $piggyBank->transactions()->create([
        'scheduled_saving_id' => $savings[1]->id,
        'user_id' => $owner->id,
        'type' => 'scheduled_add',
        'amount' => 150,
    ]);

    return [$piggyBank, $savings];
}

/**
 * @return array{covered: array<int, int>, next: ?int, leftover_minor: int, completes_goal: bool}
 */
function allocationFor(PiggyBank $piggyBank, string|float $amount): array
{
    $allocation = app(ScheduledSavingMarkService::class)->allocate($piggyBank->fresh(), $amount);

    return [
        'covered' => $allocation['covered']->pluck('id')->all(),
        'next' => $allocation['next']?->id,
        'leftover_minor' => $allocation['leftover_minor'],
        'completes_goal' => $allocation['completes_goal'],
    ];
}

beforeEach(function () {
    // An explicit UTC instant: the test environment's clock is Istanbul's
    Carbon::setTestNow(Carbon::parse('2026-10-19 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('covers the overdue saving first, then the next, and leaves the rest over (frame 6)', function () {
    [$piggyBank, $savings] = allocationPiggyBank();

    expect(allocationFor($piggyBank, 600))->toBe([
        'covered' => [$savings[3]->id, $savings[4]->id],
        'next' => $savings[5]->id,
        'leftover_minor' => 6600,
        'completes_goal' => false,
    ]);
});

it('covers nothing when the money is less than the next saving (frame 9)', function () {
    [$piggyBank, $savings] = allocationPiggyBank();

    expect(allocationFor($piggyBank, 100))->toBe([
        'covered' => [],
        'next' => $savings[3]->id,
        'leftover_minor' => 10000,
        'completes_goal' => false,
    ]);
});

it('covers every pending saving and completes the goal when the money is more than all of them (frame 10)', function () {
    [$piggyBank, $savings] = allocationPiggyBank();

    expect(allocationFor($piggyBank, 1000))->toBe([
        'covered' => [$savings[3]->id, $savings[4]->id, $savings[5]->id],
        'next' => null,
        'leftover_minor' => 20000,
        'completes_goal' => true,
    ]);
});

it('leaves nothing over when the money covers savings exactly', function () {
    [$piggyBank, $savings] = allocationPiggyBank();

    expect(allocationFor($piggyBank, 534))->toBe([
        'covered' => [$savings[3]->id, $savings[4]->id],
        'next' => $savings[5]->id,
        'leftover_minor' => 0,
        'completes_goal' => false,
    ]);
});

it('never skips a pending saving to cover a smaller later one', function () {
    [$piggyBank, $savings] = allocationPiggyBank();

    // $533 covers Nr 3 and leaves $266: not enough for Nr 4 ($267), though Nr 5 is $266
    expect(allocationFor($piggyBank, 533))->toBe([
        'covered' => [$savings[3]->id],
        'next' => $savings[4]->id,
        'leftover_minor' => 26600,
        'completes_goal' => false,
    ]);
});

it('orders by date, then saving number, not by id', function () {
    [$piggyBank, $savings] = allocationPiggyBank();

    // Created last, so it has the highest id, but it is the oldest pending saving
    $oldest = ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 6,
        'saving_date' => '2026-09-01',
        'amount' => 50,
        'status' => 'pending',
    ]);

    // Same date as Nr 4, lower number than it would sort by id alone
    $sameDate = ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 0,
        'saving_date' => '2026-10-20',
        'amount' => 10,
        'status' => 'pending',
    ]);

    expect(allocationFor($piggyBank, 600)['covered'])
        ->toBe([$oldest->id, $savings[3]->id, $sameDate->id, $savings[4]->id]);
});

it('never touches saved, skipped or replaced savings', function () {
    [$piggyBank, $savings] = allocationPiggyBank();

    $replaced = ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 3,
        'saving_date' => '2026-09-01',
        'amount' => 10,
        'status' => 'pending',
        'archived' => true,
    ]);

    $allocation = allocationFor($piggyBank, 1000);

    expect($allocation['covered'])->toBe([$savings[3]->id, $savings[4]->id, $savings[5]->id])
        ->and($allocation['covered'])->not->toContain($savings[1]->id, $savings[2]->id, $replaced->id);
});

it('covers nothing and leaves everything over when no saving is pending', function () {
    [$piggyBank, $savings] = allocationPiggyBank();
    foreach ([3, 4, 5] as $number) {
        $savings[$number]->update(['status' => 'saved']);
    }

    expect(allocationFor($piggyBank, 100))->toBe([
        'covered' => [],
        'next' => null,
        'leftover_minor' => 10000,
        'completes_goal' => false,
    ]);
});

it('counts cents exactly', function () {
    [$piggyBank, $savings] = allocationPiggyBank();
    $savings[3]->update(['amount' => '10.10']);
    $savings[4]->update(['amount' => '20.05']);

    expect(allocationFor($piggyBank, '30.15'))
        ->toMatchArray(['covered' => [$savings[3]->id, $savings[4]->id], 'leftover_minor' => 0])
        ->and(allocationFor($piggyBank, '30.14'))
        ->toMatchArray(['covered' => [$savings[3]->id], 'next' => $savings[4]->id, 'leftover_minor' => 2004]);
});

it('judges the goal by what is left to save, not by the pending savings', function () {
    [$piggyBank, $savings] = allocationPiggyBank();

    // $300 of earlier extra money leaves $550 to save, while $800 is still pending
    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'type' => 'manual_add',
        'amount' => 300,
    ]);

    expect(allocationFor($piggyBank, 549.99)['completes_goal'])->toBeFalse()
        ->and(allocationFor($piggyBank, 550)['completes_goal'])->toBeTrue();
});

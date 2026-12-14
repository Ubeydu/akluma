<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;
use App\Services\AdminMetricsService;
use Carbon\Carbon;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-14 12:00:00'));
    $this->user = User::factory()->create(['created_at' => '2026-06-01']);
});

/**
 * @param  array<int, array{0: float, 1: string}>  $ledger  amount and created_at per row
 */
function endedBank(User $user, array $attributes, array $ledger): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create(array_merge(['user_id' => $user->id], $attributes));
    foreach ($ledger as [$amount, $at]) {
        PiggyBankTransaction::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'user_id' => $user->id,
            'type' => $amount >= 0 ? 'manual_add' : 'manual_withdraw',
            'amount' => $amount,
            'created_at' => $at,
        ]);
    }

    return $piggyBank;
}

test('an emptied classic bank reached its goal by peak balance', function () {
    endedBank($this->user, [
        'type' => 'classic', 'classic_target' => 100, 'status' => 'done', 'actual_completed_at' => '2026-10-10',
    ], [[60, '2026-09-01'], [40, '2026-09-15'], [-100, '2026-10-10']]);

    expect(app(AdminMetricsService::class)->finish()['current'])->toMatchArray(['ended' => 1, 'reached' => 1]);
});

test('a scheduled bank marked done early ended short', function () {
    endedBank($this->user, [
        'type' => 'scheduled', 'final_total' => 1000, 'uptodate_final_total' => null,
        'status' => 'done', 'actual_completed_at' => '2026-10-01',
    ], [[400, '2026-09-01']]);

    expect(app(AdminMetricsService::class)->finish()['current'])->toMatchArray(['ended' => 1, 'reached' => 0, 'done_short' => 1, 'cancelled' => 0]);
});

test('the goal is the updated final total when a scheduled bank has one', function () {
    endedBank($this->user, [
        'type' => 'scheduled', 'final_total' => 1000, 'uptodate_final_total' => 400,
        'status' => 'done', 'actual_completed_at' => '2026-10-01',
    ], [[400, '2026-09-01']]);

    expect(app(AdminMetricsService::class)->finish()['current'])->toMatchArray(['ended' => 1, 'reached' => 1]);
});

test('a peak that comes from rows in id order on the same timestamp is counted once', function () {
    endedBank($this->user, [
        'type' => 'classic', 'classic_target' => 100, 'status' => 'done', 'actual_completed_at' => '2026-10-05',
    ], [[80, '2026-09-01 10:00:00'], [-50, '2026-09-01 10:00:00'], [50, '2026-09-01 10:00:00']]);

    expect(app(AdminMetricsService::class)->finish()['current'])->toMatchArray(['ended' => 1, 'reached' => 0, 'done_short' => 1, 'cancelled' => 0]);
});

test('finish splits by when the bank ended and keeps an all-time figure', function () {
    endedBank($this->user, ['type' => 'classic', 'classic_target' => 10, 'status' => 'done', 'actual_completed_at' => '2026-10-01'], [[10, '2026-09-01']]);
    endedBank($this->user, ['type' => 'classic', 'classic_target' => 10, 'status' => 'done', 'actual_completed_at' => '2026-09-01'], [[10, '2026-08-01']]);
    endedBank($this->user, ['type' => 'classic', 'classic_target' => 10, 'status' => 'cancelled', 'cancelled_at' => null], [[5, '2026-08-01']]);
    endedBank($this->user, ['type' => 'classic', 'classic_target' => 10, 'status' => 'done', 'actual_completed_at' => '2026-07-01'], [[10, '2026-06-01']]);

    $finish = app(AdminMetricsService::class)->finish();

    expect($finish['current'])->toMatchArray(['ended' => 1, 'reached' => 1])
        ->and($finish['previous'])->toMatchArray(['ended' => 1, 'reached' => 1])
        ->and($finish['all_time'])->toMatchArray(['ended' => 4, 'reached' => 3, 'done_short' => 0, 'cancelled' => 1]);
});

test('active banks, classic banks without a target and other accounts are left out', function () {
    endedBank($this->user, ['type' => 'classic', 'classic_target' => 10, 'status' => 'active'], [[10, '2026-09-01']]);
    endedBank($this->user, ['type' => 'classic', 'classic_target' => null, 'status' => 'done', 'actual_completed_at' => '2026-10-01'], [[10, '2026-09-01']]);
    foreach ([User::factory()->excluded()->create(), User::factory()->admin()->create()] as $owner) {
        endedBank($owner, ['type' => 'classic', 'classic_target' => 10, 'status' => 'done', 'actual_completed_at' => '2026-10-01'], [[10, '2026-09-01']]);
    }

    expect(app(AdminMetricsService::class)->finish()['all_time'])->toMatchArray(['ended' => 0, 'reached' => 0]);
});

test('the overview shows finish with its counts', function () {
    endedBank($this->user, ['type' => 'classic', 'classic_target' => 10, 'status' => 'done', 'actual_completed_at' => '2026-10-01'], [[10, '2026-09-01']]);
    endedBank($this->user, ['type' => 'classic', 'classic_target' => 10, 'status' => 'done', 'actual_completed_at' => '2026-10-02'], [[4, '2026-09-01']]);

    $this->actingAs(User::factory()->admin()->create())->get('/admin')
        ->assertOk()
        ->assertSeeText('1 of 2 reached their goal (50%)')
        ->assertSeeText('1 marked done short · 0 cancelled')
        ->assertSeeText('All time: 1 of 2 reached their goal (50%) · 1 marked done short · 0 cancelled');
});

test('a cancelled bank counts as cancelled even after reaching its goal', function () {
    endedBank($this->user, [
        'type' => 'classic', 'classic_target' => 100, 'status' => 'cancelled', 'cancelled_at' => '2026-10-05',
    ], [[100, '2026-09-01']]);
    endedBank($this->user, [
        'type' => 'classic', 'classic_target' => 100, 'status' => 'done', 'actual_completed_at' => '2026-10-05',
    ], [[100, '2026-09-01']]);

    expect(app(AdminMetricsService::class)->finish()['current'])
        ->toBe(['ended' => 2, 'reached' => 1, 'done_short' => 0, 'cancelled' => 1]);
});

<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Models\UserActivityDay;
use App\Services\AdminMetricsService;
use Carbon\Carbon;

/**
 * Wednesday 2026-10-14 noon. Today's Keep window is savings due Sep 7 to Oct 7; the
 * comparison 30 days earlier (Sep 14) judges savings due Aug 8 to Sep 7.
 */
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-14 12:00:00'));
    $this->user = User::factory()->create(['created_at' => '2026-06-01']);
});

function scheduledBank(User $user, array $attributes = []): PiggyBank
{
    return PiggyBank::factory()->create(array_merge([
        'user_id' => $user->id,
        'type' => 'scheduled',
        'status' => 'active',
        'created_at' => '2026-07-01',
    ], $attributes));
}

function dueSaving(PiggyBank $piggyBank, string $date, string $status = 'pending', array $attributes = []): ScheduledSaving
{
    return ScheduledSaving::factory()->create(array_merge([
        'piggy_bank_id' => $piggyBank->id,
        'saving_date' => $date,
        'status' => $status,
        'archived' => false,
    ], $attributes));
}

function tick(ScheduledSaving $saving, string $at, float $amount = 50): void
{
    PiggyBankTransaction::factory()->scheduledAdd()->create([
        'piggy_bank_id' => $saving->piggy_bank_id,
        'user_id' => $saving->piggyBank->user_id,
        'amount' => $amount,
        'scheduled_saving_id' => $saving->id,
        'created_at' => $at,
    ]);
}

function keepNow(): array
{
    return app(AdminMetricsService::class)->keep()['current'];
}

test('a bank with every due saving saved or skipped is on track', function () {
    $piggyBank = scheduledBank($this->user);
    $saved = dueSaving($piggyBank, '2026-09-20', 'saved');
    tick($saved, '2026-09-20 09:00:00');
    dueSaving($piggyBank, '2026-10-01', 'skipped');

    expect(keepNow())->toMatchArray(['on_track' => 1, 'behind' => 0, 'nothing_due' => 0]);
});

test('one pending due saving puts the bank behind', function () {
    $piggyBank = scheduledBank($this->user);
    tick(dueSaving($piggyBank, '2026-09-20', 'saved'), '2026-09-20');
    dueSaving($piggyBank, '2026-10-01');

    expect(keepNow())->toMatchArray(['on_track' => 0, 'behind' => 1]);
});

test('a saving due less than seven days ago is within the grace period', function () {
    $piggyBank = scheduledBank($this->user);
    tick(dueSaving($piggyBank, '2026-09-30', 'saved'), '2026-09-30');
    dueSaving($piggyBank, '2026-10-11');

    expect(keepNow())->toMatchArray(['on_track' => 1, 'behind' => 0]);
});

test('a bank with nothing due in the window is nothing due, not behind', function () {
    $piggyBank = scheduledBank($this->user);
    dueSaving($piggyBank, '2026-12-01');

    expect(keepNow())->toMatchArray(['on_track' => 0, 'behind' => 0, 'nothing_due' => 1]);
});

test('archived savings are ignored', function () {
    $piggyBank = scheduledBank($this->user);
    tick(dueSaving($piggyBank, '2026-09-20', 'saved'), '2026-09-20');
    dueSaving($piggyBank, '2026-09-25', 'pending', ['archived' => true]);

    expect(keepNow())->toMatchArray(['on_track' => 1, 'behind' => 0]);
});

test('a ticked then unticked saving is not saved', function () {
    $piggyBank = scheduledBank($this->user);
    $saving = dueSaving($piggyBank, '2026-09-20');
    tick($saving, '2026-09-20', 50);
    tick($saving, '2026-09-21', -50);

    expect(keepNow())->toMatchArray(['on_track' => 0, 'behind' => 1]);
});

test('a saved saving from before the ledger link counts as saved', function () {
    $piggyBank = scheduledBank($this->user);
    dueSaving($piggyBank, '2026-09-20', 'saved');

    expect(keepNow())->toMatchArray(['on_track' => 1, 'behind' => 0]);
});

test('a late tick is not credited in the figure from 30 days earlier', function () {
    $piggyBank = scheduledBank($this->user);
    $saving = dueSaving($piggyBank, '2026-09-01', 'saved');
    tick($saving, '2026-09-20');

    $previous = app(AdminMetricsService::class)->keep()['previous'];

    expect($previous)->toMatchArray(['on_track' => 0, 'behind' => 1])
        ->and($previous['measured_at']->toDateString())->toBe('2026-09-14');
});

test('paused banks are not judged, and ended banks count only before they ended', function () {
    dueSaving(scheduledBank($this->user, ['status' => 'paused']), '2026-09-20');
    $done = scheduledBank($this->user, ['status' => 'done', 'actual_completed_at' => '2026-10-01']);
    tick(dueSaving($done, '2026-09-01', 'saved'), '2026-09-01');

    expect(keepNow())->toMatchArray(['on_track' => 0, 'behind' => 0, 'nothing_due' => 0])
        ->and(app(AdminMetricsService::class)->keep()['previous'])->toMatchArray(['on_track' => 1]);
});

test('classic banks are kept up with a saving in the last 90 days', function (string $savedAt, int $keptUp) {
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $this->user->id, 'type' => 'classic', 'status' => 'active', 'created_at' => '2026-05-01',
    ]);
    PiggyBankTransaction::factory()->manualAdd()->create([
        'piggy_bank_id' => $piggyBank->id, 'user_id' => $this->user->id, 'amount' => 10, 'created_at' => $savedAt,
    ]);

    expect(keepNow())->toMatchArray(['kept_up' => $keptUp, 'classic' => 1]);
})->with([
    '89 days ago' => ['2026-07-17 12:00:00', 1],
    '91 days ago' => ['2026-07-15 12:00:00', 0],
]);

test('a withdrawal does not keep a classic bank up', function () {
    $piggyBank = PiggyBank::factory()->create(['user_id' => $this->user->id, 'type' => 'classic', 'status' => 'active']);
    PiggyBankTransaction::factory()->manualWithdraw()->create([
        'piggy_bank_id' => $piggyBank->id, 'user_id' => $this->user->id, 'amount' => 10, 'created_at' => '2026-10-10',
    ]);

    expect(keepNow())->toMatchArray(['kept_up' => 0, 'classic' => 1]);
});

test('excluded and admin accounts are left out of keep', function () {
    foreach ([User::factory()->excluded()->create(), User::factory()->admin()->create()] as $owner) {
        dueSaving(scheduledBank($owner), '2026-09-20');
    }

    expect(keepNow())->toMatchArray(['on_track' => 0, 'behind' => 0, 'nothing_due' => 0]);
});

test('retention counts signups with activity in the following month', function () {
    $back = User::factory()->create(['created_at' => '2026-08-10']);
    UserActivityDay::factory()->create(['user_id' => $back->id, 'date' => '2026-09-05']);
    $onlySameMonth = User::factory()->create(['created_at' => '2026-08-12']);
    UserActivityDay::factory()->create(['user_id' => $onlySameMonth->id, 'date' => '2026-08-20']);
    $excluded = User::factory()->excluded()->create(['created_at' => '2026-08-15']);
    UserActivityDay::factory()->create(['user_id' => $excluded->id, 'date' => '2026-09-05']);
    $september = User::factory()->create(['created_at' => '2026-09-10']);
    UserActivityDay::factory()->create(['user_id' => $september->id, 'date' => '2026-10-02']);

    $retention = app(AdminMetricsService::class)->retentionByMonth();

    expect($retention)->toHaveCount(2)
        ->and($retention[0])->toMatchArray(['signups' => 1, 'retained' => 1, 'complete' => false])
        ->and($retention[0]['month']->format('Y-m'))->toBe('2026-09')
        ->and($retention[1])->toMatchArray(['signups' => 2, 'retained' => 1, 'complete' => true]);
});

test('the overview words keep and retention with their counts', function () {
    $piggyBank = scheduledBank($this->user);
    tick(dueSaving($piggyBank, '2026-09-20', 'saved'), '2026-09-20');
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get('/admin')
        ->assertOk()
        ->assertSeeTextInOrder(['Scheduled on track', '100%', '1 of 1'])
        ->assertSeeText('0 more scheduled had no saving due')
        ->assertSeeTextInOrder(['Classic got money', 'None yet', '0 of 0'])
        ->assertSeeText('Signed up in August 2026: 0 of 0 came back in September');
});

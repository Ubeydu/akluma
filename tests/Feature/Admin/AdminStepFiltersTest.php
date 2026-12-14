<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Models\UserActivityDay;
use Carbon\Carbon;

/**
 * Wednesday 2026-10-14 noon, as in the other overview tests: Arrive's week is Oct 5 to 11,
 * Start's is Sep 28 to Oct 4, and Keep's window is savings due Sep 7 to Oct 7.
 */
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-14 12:00:00'));
    $this->admin = User::factory()->admin()->create(['created_at' => now()->subYear()]);
});

function stepList(object $test, array $query): array
{
    $response = $test->actingAs($test->admin)->get(route('admin.users.index', $query));
    $response->assertOk();

    return [$response, $response->viewData('users')->pluck('id')->sort()->values()->all()];
}

function onTrackBankFor(User $user): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $user->id, 'type' => 'scheduled', 'status' => 'active', 'created_at' => '2026-07-01',
    ]);
    ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id, 'saving_date' => '2026-09-20', 'status' => 'skipped', 'archived' => false,
    ]);

    return $piggyBank;
}

function behindBankFor(User $user): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $user->id, 'type' => 'scheduled', 'status' => 'active', 'created_at' => '2026-07-01',
    ]);
    ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id, 'saving_date' => '2026-09-20', 'status' => 'pending', 'archived' => false,
    ]);

    return $piggyBank;
}

test('arrive and start steps list the users the overview counts', function () {
    $started = User::factory()->create(['created_at' => '2026-09-29']);
    $piggyBank = PiggyBank::factory()->create(['user_id' => $started->id]);
    PiggyBankTransaction::factory()->manualAdd()->create([
        'piggy_bank_id' => $piggyBank->id, 'user_id' => $started->id, 'amount' => 10, 'created_at' => '2026-09-30',
    ]);
    $notStarted = User::factory()->create(['created_at' => '2026-10-01']);
    User::factory()->excluded()->create(['created_at' => '2026-09-30']);
    $lastWeek = User::factory()->create(['created_at' => '2026-10-06']);

    $start = $this->actingAs($this->admin)->get('/admin')->viewData('overview')['start']['current'];
    [, $signedUp] = stepList($this, ['step' => 'signed_up', 'week' => '2026-09-28']);
    [, $startedList] = stepList($this, ['step' => 'started', 'week' => '2026-09-28']);
    [, $arriveList] = stepList($this, ['step' => 'signed_up', 'week' => '2026-10-05']);

    expect($signedUp)->toBe(collect([$started->id, $notStarted->id])->sort()->values()->all())
        ->and(count($signedUp))->toBe($start['signups'])
        ->and($startedList)->toBe([$started->id])
        ->and(count($startedList))->toBe($start['started'])
        ->and($arriveList)->toBe([$lastWeek->id]);
});

test('the keeping up step lists each owner once, with the piggy bank note', function () {
    $twoOnTrack = User::factory()->create(['created_at' => '2026-06-01']);
    onTrackBankFor($twoOnTrack);
    onTrackBankFor($twoOnTrack);
    behindBankFor(User::factory()->create(['created_at' => '2026-06-01']));
    onTrackBankFor(User::factory()->excluded()->create());

    [$response, $keepingUp] = stepList($this, ['step' => 'keeping_up']);

    expect($keepingUp)->toBe([$twoOnTrack->id]);
    $response->assertSeeText('Keeping up: a scheduled piggy bank on track or a classic one with money in 90 days as of Oct 14')
        ->assertSeeText('one user with several of them appears once here');
});

test('the keeping up badge marks users with a bank on track or a classic bank with money', function () {
    $onTrack = User::factory()->create(['email' => 'ontrack@example.com']);
    onTrackBankFor($onTrack);
    $behind = User::factory()->create(['email' => 'behind@example.com']);
    behindBankFor($behind);
    $classic = User::factory()->create(['email' => 'classic@example.com']);
    $classicBank = PiggyBank::factory()->create(['user_id' => $classic->id, 'type' => 'classic', 'status' => 'active']);
    PiggyBankTransaction::factory()->manualAdd()->create([
        'piggy_bank_id' => $classicBank->id, 'user_id' => $classic->id, 'amount' => 5, 'created_at' => '2026-10-01',
    ]);
    $badge = '>Keeping up</span>';

    $this->actingAs($this->admin)->get('/admin/users?search=ontrack')->assertSee($badge, false);
    $this->actingAs($this->admin)->get('/admin/users?search=classic')->assertSee($badge, false);
    $this->actingAs($this->admin)->get('/admin/users?search=behind')->assertDontSee($badge, false);

    [, $keepingUp] = stepList($this, ['step' => 'keeping_up']);
    expect($keepingUp)->toBe(collect([$onTrack->id, $classic->id])->sort()->values()->all());
});

test('the reached step lists owners of done piggy banks that reached their goal', function () {
    $make = function (string $status, float $saved): User {
        $user = User::factory()->create();
        $piggyBank = PiggyBank::factory()->create([
            'user_id' => $user->id, 'type' => 'classic', 'classic_target' => 100, 'status' => $status,
            'actual_completed_at' => $status === 'done' ? '2026-10-05' : null,
            'cancelled_at' => $status === 'cancelled' ? '2026-10-05' : null,
        ]);
        PiggyBankTransaction::factory()->manualAdd()->create([
            'piggy_bank_id' => $piggyBank->id, 'user_id' => $user->id, 'amount' => $saved, 'created_at' => '2026-09-01',
        ]);

        return $user;
    };
    $reached = $make('done', 100);
    $make('done', 40);
    $make('cancelled', 100);

    expect(stepList($this, ['step' => 'reached', 'period' => 'current'])[1])->toBe([$reached->id])
        ->and(stepList($this, ['step' => 'reached', 'period' => 'previous'])[1])->toBe([]);
});

test('the retention step lists the month signups who came back', function () {
    $back = User::factory()->create(['created_at' => '2026-08-10']);
    UserActivityDay::factory()->create(['user_id' => $back->id, 'date' => '2026-09-05']);
    User::factory()->create(['created_at' => '2026-08-12']);

    expect(stepList($this, ['step' => 'retained', 'month' => '2026-08'])[1])->toBe([$back->id]);
});

test('a malformed step falls back to the unfiltered list', function (array $query) {
    $user = User::factory()->create();

    [$response, $ids] = stepList($this, $query);

    expect($ids)->toContain($user->id);
    $response->assertDontSeeText('Clear step');
})->with([
    'unknown step' => [['step' => 'bogus']],
    'removed step' => [['step' => 'cancelled']],
    'week not a Monday' => [['step' => 'signed_up', 'week' => '2026-10-06']],
    'week malformed' => [['step' => 'signed_up', 'week' => 'yesterday']],
    'month malformed' => [['step' => 'retained', 'month' => '2026-13']],
]);

test('each overview cell has one labelled link to its step', function () {
    $response = $this->actingAs($this->admin)->get('/admin');

    $response->assertOk()
        ->assertSee(e(route('admin.users.index', ['step' => 'signed_up', 'week' => '2026-10-05'])), false)
        ->assertSee(e(route('admin.users.index', ['step' => 'started', 'week' => '2026-09-28'])), false)
        ->assertSee(e(route('admin.users.index', ['step' => 'keeping_up', 'as_of' => 'previous'])), false)
        ->assertSee(e(route('admin.users.index', ['step' => 'reached', 'period' => 'current'])), false)
        ->assertSee(e(route('admin.users.index', ['step' => 'retained', 'month' => '2026-08'])), false)
        ->assertSeeText('See who signed up →')
        ->assertSeeText("See who's keeping up →");

    expect(substr_count($response->getContent(), 'step='))->toBe(10);
});

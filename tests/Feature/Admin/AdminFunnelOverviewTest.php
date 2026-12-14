<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\AdminMetricsService;
use Carbon\Carbon;

/**
 * Wednesday 2026-10-14 noon: the last full week is Oct 5 to 11, and the latest week whose
 * signups are all 7 days old is Sep 28 to Oct 4.
 */
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-14 12:00:00'));
    $this->admin = User::factory()->admin()->create(['created_at' => now()->subYear()]);
});

function saveMoney(User $user, string $at, float $amount = 20, string $type = 'manual_add', ?int $savingId = null): void
{
    $piggyBank = PiggyBank::factory()->create(['user_id' => $user->id, 'created_at' => Carbon::parse($at)]);
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $user->id,
        'type' => $type,
        'amount' => $amount,
        'scheduled_saving_id' => $savingId,
        'created_at' => Carbon::parse($at),
    ]);
}

test('arrive counts organic signups in the last full week by sign-up method', function () {
    User::factory()->create(['created_at' => '2026-10-05 00:00:00', 'registration_method' => User::REGISTRATION_GOOGLE]);
    User::factory()->create(['created_at' => '2026-10-11 23:59:59', 'registration_method' => User::REGISTRATION_PASSWORD]);
    User::factory()->create(['created_at' => '2026-10-08', 'registration_method' => null]);
    User::factory()->create(['created_at' => '2026-10-07', 'registration_method' => User::REGISTRATION_EMAIL_CODE]);
    User::factory()->excluded()->create(['created_at' => '2026-10-07']);
    User::factory()->admin()->create(['created_at' => '2026-10-07']);
    User::factory()->create(['created_at' => '2026-10-12']);
    User::factory()->create(['created_at' => '2026-10-01', 'registration_method' => User::REGISTRATION_GOOGLE]);

    $arrive = $this->actingAs($this->admin)->get('/admin')->viewData('overview')['arrive'];

    expect($arrive['current']['total'])->toBe(4)
        ->and($arrive['current']['by_method'])->toBe([
            'google' => 1, 'password' => 1, 'email_code' => 1, 'unknown' => 1,
        ])
        ->and($arrive['current']['start']->toDateString())->toBe('2026-10-05')
        ->and($arrive['previous']['total'])->toBe(1)
        ->and($arrive['previous']['by_method']['google'])->toBe(1);
});

test('start judges the latest week whose signups are all seven days old', function () {
    $startedInTime = User::factory()->create(['created_at' => '2026-09-29 10:00:00']);
    saveMoney($startedInTime, '2026-10-06 09:00:00');

    $savedTooLate = User::factory()->create(['created_at' => '2026-09-30 10:00:00']);
    saveMoney($savedTooLate, '2026-10-07 10:00:01');

    $onlyStartingAmount = User::factory()->create(['created_at' => '2026-10-01']);
    saveMoney($onlyStartingAmount, '2026-10-01', type: 'starting_amount');

    $tickedThenUnticked = User::factory()->create(['created_at' => '2026-10-02']);
    $piggyBank = PiggyBank::factory()->create(['user_id' => $tickedThenUnticked->id, 'created_at' => '2026-10-03']);
    $saving = ScheduledSaving::factory()->create(['piggy_bank_id' => $piggyBank->id]);
    foreach ([50, -50] as $amount) {
        PiggyBankTransaction::factory()->scheduledAdd()->create([
            'piggy_bank_id' => $piggyBank->id,
            'user_id' => $tickedThenUnticked->id,
            'amount' => $amount,
            'scheduled_saving_id' => $saving->id,
            'created_at' => '2026-10-03',
        ]);
    }

    $ticked = User::factory()->create(['created_at' => '2026-10-04 23:00:00']);
    $tickedBank = PiggyBank::factory()->create(['user_id' => $ticked->id, 'created_at' => '2026-10-05 08:00:00']);
    $tickedSaving = ScheduledSaving::factory()->create(['piggy_bank_id' => $tickedBank->id]);
    PiggyBankTransaction::factory()->scheduledAdd()->create([
        'piggy_bank_id' => $tickedBank->id,
        'user_id' => $ticked->id,
        'amount' => 50,
        'scheduled_saving_id' => $tickedSaving->id,
        'created_at' => '2026-10-05 08:00:00',
    ]);

    $excluded = User::factory()->excluded()->create(['created_at' => '2026-09-29']);
    saveMoney($excluded, '2026-09-30');

    $lastWeek = User::factory()->create(['created_at' => '2026-10-06']);
    saveMoney($lastWeek, '2026-10-06');

    $previousWeek = User::factory()->create(['created_at' => '2026-09-22']);
    saveMoney($previousWeek, '2026-09-23');

    $start = $this->actingAs($this->admin)->get('/admin')->viewData('overview')['start'];

    expect($start['current']['start']->toDateString())->toBe('2026-09-28')
        ->and($start['current']['signups'])->toBe(5)
        ->and($start['current']['created'])->toBe(4)
        ->and($start['current']['started'])->toBe(2)
        ->and($start['previous']['signups'])->toBe(1)
        ->and($start['previous']['started'])->toBe(1);
});

test('the judgeable week moves on only once its last signup is seven days old', function () {
    $this->travelTo(Carbon::parse('2026-10-11 23:59:59'));
    expect(app(AdminMetricsService::class)->latestJudgeableWeekStart()->toDateString())->toBe('2026-09-21');

    $this->travelTo(Carbon::parse('2026-10-12 00:00:00'));
    expect(app(AdminMetricsService::class)->latestJudgeableWeekStart()->toDateString())->toBe('2026-09-28');
});

test('the overview shows each rate with its count', function () {
    $user = User::factory()->create(['created_at' => '2026-09-29']);
    saveMoney($user, '2026-09-30');
    User::factory()->create(['created_at' => '2026-09-30']);

    $this->actingAs($this->admin)->get('/admin')
        ->assertOk()
        ->assertSeeTextInOrder(['50%', '1 of 2 put money in'])
        ->assertSeeTextInOrder(['Created a piggy bank', '1 of 2 (50%)'])
        ->assertSeeTextInOrder(['Created one, no money yet', '0'])
        ->assertSeeText('Before: 0 of 0 put money in');
});

test('each card compares now with before in a chip (#914)', function () {
    User::factory()->count(3)->create(['created_at' => '2026-10-06']);
    User::factory()->create(['created_at' => '2026-09-30']);

    $startedBefore = User::factory()->create(['created_at' => '2026-09-22']);
    saveMoney($startedBefore, '2026-09-23');
    $startedNow = User::factory()->create(['created_at' => '2026-09-29']);
    saveMoney($startedNow, '2026-09-30');

    $this->actingAs($this->admin)->get('/admin')
        ->assertOk()
        ->assertSeeText('▲ 1 from 2')
        ->assertSeeText('▼ from 100%')
        ->assertSeeText('Before: 1 of 1 put money in (100%)');
});

test('a period with no one to judge shows none yet and no chip (#914)', function () {
    $html = $this->actingAs($this->admin)->get('/admin')->assertOk()->getContent();

    expect(substr_count($html, 'None yet'))->toBe(4)
        ->and($html)->not->toContain(' from ')
        ->and(substr_count($html, 'Same as before'))->toBe(1);
});

test('created counts a piggy bank made within seven days of signup, guest ones included', function () {
    $guestFirst = User::factory()->create(['created_at' => '2026-09-29 10:00:00']);
    PiggyBank::factory()->create(['user_id' => $guestFirst->id, 'created_at' => '2026-09-29 09:50:00']);

    $inTime = User::factory()->create(['created_at' => '2026-09-30 10:00:00']);
    PiggyBank::factory()->create(['user_id' => $inTime->id, 'created_at' => '2026-10-07 10:00:00']);

    $tooLate = User::factory()->create(['created_at' => '2026-10-01 10:00:00']);
    PiggyBank::factory()->create(['user_id' => $tooLate->id, 'created_at' => '2026-10-08 10:00:01']);

    User::factory()->create(['created_at' => '2026-10-02']);

    $start = app(AdminMetricsService::class)->start()['current'];

    expect($start)->toMatchArray(['signups' => 4, 'created' => 2, 'started' => 0]);
});

<?php

use App\Mail\WeeklyMetricsMail;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-19 06:00:00'));
    config(['mail.admin_address' => 'ops@example.test']);
    Mail::fake();
});

test('it emails the overview to the admin address', function () {
    User::factory()->create(['created_at' => '2026-10-13', 'registration_method' => User::REGISTRATION_GOOGLE]);
    User::factory()->excluded()->create(['created_at' => '2026-10-13']);

    $this->artisan('app:send-weekly-metrics-email')
        ->expectsOutputToContain('Weekly metrics email sent to ops@example.test')
        ->assertSuccessful();

    Mail::assertSent(WeeklyMetricsMail::class, 1);
    Mail::assertSent(WeeklyMetricsMail::class, fn (WeeklyMetricsMail $mail) => $mail->hasTo('ops@example.test')
        && $mail->hasSubject('Akluma weekly: 1 signup, week of Oct 12')
        && $mail->overview['arrive']['current']['total'] === 1);
});

test('the email carries every after-signup step with its count', function () {
    $user = User::factory()->create(['created_at' => '2026-10-06 10:00:00']);
    $piggyBank = PiggyBank::factory()->create(['user_id' => $user->id, 'created_at' => '2026-10-06 11:00:00']);
    PiggyBankTransaction::factory()->manualAdd()->create([
        'piggy_bank_id' => $piggyBank->id, 'user_id' => $user->id, 'amount' => 10, 'created_at' => '2026-10-07',
    ]);
    User::factory()->create(['created_at' => '2026-10-07']);

    $this->artisan('app:send-weekly-metrics-email')->assertSuccessful();

    Mail::assertSent(WeeklyMetricsMail::class, function (WeeklyMetricsMail $mail) {
        $mail->assertSeeInText('Arrive')
            ->assertSeeInOrderInText(['1 of 2', 'created a piggy bank (50%)', '1 of 2', 'put money in (50%)'])
            ->assertSeeInText('scheduled piggy banks on track')
            ->assertSeeInText('reached their goal')
            ->assertSeeInText('Visitors are in Plausible');

        return true;
    });
});

test('it is scheduled for Monday at 06:00 UTC', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command ?? '', 'app:send-weekly-metrics-email'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 6 * * 1');
});

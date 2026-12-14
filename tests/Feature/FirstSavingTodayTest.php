<?php

use App\Enums\ReplanMode;
use App\Http\Controllers\PiggyBankCreateController;
use App\Jobs\SendSavingReminderJob;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ReminderDayService;
use App\Services\ScheduleRecalculationService;
use Brick\Money\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * A first saving on the saver's today (#962): the summaries say it gets no reminder email,
 * and remember beside the schedule that they said so. The clock is frozen on Thursday
 * 8 October 2026 at noon UTC.
 */
function firstSavingTodayStep1(string $strategy, ?string $startDate): array
{
    return [
        'chosen_strategy' => $strategy,
        'pick_date_step1' => [
            'name' => 'Start today',
            'currency' => 'EUR',
            'price' => Money::of(1200, 'EUR'),
            'starting_amount' => null,
            'link' => null,
            'details' => null,
            'preview' => [],
            'start_date' => $startDate,
        ],
    ];
}

/**
 * Walk step 3 of either strategy for one frequency, then open its summary.
 *
 * @param  array<string, int>  $savingDay
 */
function firstSavingTodaySummary(string $strategy, string $frequency, array $savingDay = [], string $purchaseDate = '2027-06-01'): TestResponse
{
    if ($strategy === 'enter-saving-amount') {
        $json = test()
            ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', ['saving_amount_whole' => 100, ...$savingDay])
            ->assertOk()
            ->json();

        test()->post('/en/create-piggy-bank/enter-saving-amount/process-step-3', [
            'selected_frequency' => $frequency,
            'saving_amount' => '100.00',
            'target_dates' => json_encode($json['options']),
            'weekday' => $savingDay['weekday'] ?? '',
            'day_of_month' => $savingDay['day_of_month'] ?? '',
        ])->assertSessionHasNoErrors();
    } else {
        test()->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => $purchaseDate, ...$savingDay])
            ->assertOk();
        test()->postJson('/create-piggy-bank/pick-date/store-frequency', ['frequency_type' => $frequency])->assertOk();
    }

    return test()->get("/en/create-piggy-bank/{$strategy}/show-summary")->assertOk();
}

beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-10-08 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('says a first saving today gets no reminder email, and remembers that it said so', function (string $strategy) {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingTodayStep1($strategy, '2026-10-08'));

    firstSavingTodaySummary($strategy, 'days')
        ->assertSee("You won't get a reminder email for today's saving.");

    expect(collect(session('payment_schedule'))->first()['date'])->toBe('2026-10-08')
        ->and(session(PiggyBankCreateController::FIRST_SAVING_IS_TODAY_SESSION_KEY))->toBeTrue();
})->with(['pick-date', 'enter-saving-amount']);

it('says nothing about reminders when the first saving is not today', function (string $strategy, ?string $startDate, array $savingDay) {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingTodayStep1($strategy, $startDate));

    firstSavingTodaySummary($strategy, 'weeks', $savingDay)
        ->assertDontSee("You won't get a reminder email for today's saving.");

    expect(session(PiggyBankCreateController::FIRST_SAVING_IS_TODAY_SESSION_KEY))->toBeFalse();
})->with([
    'pick-date, tomorrow' => ['pick-date', null, []],
    'enter-amount, tomorrow' => ['enter-saving-amount', null, []],
    'pick-date, today with Monday chosen' => ['pick-date', '2026-10-08', ['weekday' => 1]],
    'enter-amount, today with Monday chosen' => ['enter-saving-amount', '2026-10-08', ['weekday' => 1]],
]);

it('lands a chosen weekday that is today on today and says so', function (string $strategy) {
    // 8 October 2026 is a Thursday
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingTodayStep1($strategy, '2026-10-08'));

    firstSavingTodaySummary($strategy, 'weeks', ['weekday' => 4])
        ->assertSee("You won't get a reminder email for today's saving.");

    expect(collect(session('payment_schedule'))->first()['date'])->toBe('2026-10-08');
})->with(['pick-date', 'enter-saving-amount']);

it('judges today in the signed-in saver\'s timezone', function () {
    // 22:00 UTC on 8 October is already the 9th in Istanbul
    Carbon::setTestNow(Carbon::parse('2026-10-08 22:00:00', 'UTC'));
    actingAs(User::factory()->create(['timezone' => 'Europe/Istanbul']))->withSession(firstSavingTodayStep1('pick-date', '2026-10-09'));

    firstSavingTodaySummary('pick-date', 'days')
        ->assertSee("You won't get a reminder email for today's saving.");
});

it('does not call a final saving dated today a calculation error', function () {
    // A one-payment yearly card, which only a crafted request can pick: today to tomorrow
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingTodayStep1('pick-date', '2026-10-08'));

    $response = firstSavingTodaySummary('pick-date', 'years', [], '2026-10-09');

    expect(collect(session('payment_schedule'))->pluck('date')->all())->toBe(['2026-10-08']);
    $response->assertDontSee('Due to a calculation error')
        ->assertSee("You won't get a reminder email for today's saving.");
});

it('forgets what the summary said once the plan changes', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingTodayStep1('pick-date', '2026-10-08'));
    firstSavingTodaySummary('pick-date', 'days');

    $this->postJson('/create-piggy-bank/pick-date/store-frequency', ['frequency_type' => 'weeks'])->assertOk();

    expect(session()->has(PiggyBankCreateController::FIRST_SAVING_IS_TODAY_SESSION_KEY))->toBeFalse();
});

/**
 * The created rows' dates and flags, in saving order.
 *
 * @return array<int, array{0: string, 1: bool}>
 */
function firstSavingTodayCreatedRows(): array
{
    return PiggyBank::latest('id')->first()->scheduledSavings()->orderBy('saving_number')->get()
        ->map(fn (ScheduledSaving $saving) => [$saving->saving_date->toDateString(), $saving->skip_reminder])
        ->all();
}

it('creates a first saving today without a reminder, and every later one with it', function (string $strategy) {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingTodayStep1($strategy, '2026-10-08'));

    firstSavingTodaySummary($strategy, 'days');
    $this->post("/en/create-piggy-bank/{$strategy}/store")->assertRedirect();

    $rows = firstSavingTodayCreatedRows();

    expect($rows[0])->toBe(['2026-10-08', true])
        ->and($rows[1])->toBe(['2026-10-09', false])
        ->and(collect($rows)->where(1, true))->toHaveCount(1);
})->with(['pick-date', 'enter-saving-amount']);

it('flags nothing when the first saving is not today', function (string $strategy, ?string $startDate, array $savingDay) {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingTodayStep1($strategy, $startDate));

    firstSavingTodaySummary($strategy, 'weeks', $savingDay);
    $this->post("/en/create-piggy-bank/{$strategy}/store")->assertRedirect();

    expect(collect(firstSavingTodayCreatedRows())->where(1, true))->toBeEmpty();
})->with([
    'pick-date, tomorrow' => ['pick-date', null, []],
    'enter-amount, tomorrow' => ['enter-saving-amount', null, []],
    'pick-date, today with Monday chosen' => ['pick-date', '2026-10-08', ['weekday' => 1]],
    'enter-amount, today with Monday chosen' => ['enter-saving-amount', '2026-10-08', ['weekday' => 1]],
]);

it('flags a chosen day of the month that is today', function (string $strategy) {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingTodayStep1($strategy, '2026-10-08'));

    firstSavingTodaySummary($strategy, 'months', ['day_of_month' => 8], '2027-12-01');
    $this->post("/en/create-piggy-bank/{$strategy}/store")->assertRedirect();

    expect(firstSavingTodayCreatedRows()[0])->toBe(['2026-10-08', true]);
})->with(['pick-date', 'enter-saving-amount']);

it('sends a plan built before midnight back to the summary instead of creating it', function (string $strategy, ?string $startDate, string $rebuiltFirst, bool $rebuiltToday) {
    Carbon::setTestNow(Carbon::parse('2026-10-08 23:59:59', 'UTC'));
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(firstSavingTodayStep1($strategy, $startDate));
    firstSavingTodaySummary($strategy, 'days');

    Carbon::setTestNow(Carbon::parse('2026-10-09 00:00:01', 'UTC'));

    $this->post("/en/create-piggy-bank/{$strategy}/store")
        ->assertRedirect("/en/create-piggy-bank/{$strategy}/show-summary")
        ->assertSessionHas(PiggyBankCreateController::PLAN_NOTICE_SESSION_KEY, 'Your plan changed. Check it and create again.');

    expect(PiggyBank::count())->toBe(0);

    $summary = $this->get("/en/create-piggy-bank/{$strategy}/show-summary")->assertOk();
    $rebuiltToday
        ? $summary->assertSee("You won't get a reminder email for today's saving.")
        : $summary->assertDontSee("You won't get a reminder email for today's saving.");
    $this->post("/en/create-piggy-bank/{$strategy}/store")->assertRedirect();

    expect(firstSavingTodayCreatedRows()[0])->toBe([$rebuiltFirst, $rebuiltToday]);
})->with([
    // A passed Today start becomes the new today, announced again before Create
    'pick-date, Today has passed' => ['pick-date', '2026-10-08', '2026-10-09', true],
    'enter-amount, Today has passed' => ['enter-saving-amount', '2026-10-08', '2026-10-09', true],
    'pick-date, Tomorrow became today' => ['pick-date', null, '2026-10-10', false],
    'enter-amount, Tomorrow became today' => ['enter-saving-amount', null, '2026-10-10', false],
]);

/**
 * A pending saving dated today for a UTC user with email reminders on.
 */
function firstSavingTodayReminderRow(bool $skipReminder): ScheduledSaving
{
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $piggyBank = PiggyBank::factory()->active()->create(['user_id' => $user->id]);

    return ScheduledSaving::create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'amount' => 100,
        'status' => 'pending',
        'saving_date' => now()->toDateString(),
        'archived' => false,
        'skip_reminder' => $skipReminder,
    ]);
}

it('never sends a reminder for a flagged saving, while its unflagged neighbour goes out', function (string $command) {
    Queue::fake();
    config(['app.reminders_test_mode' => false]);
    // 09:30 UTC: the sending hour for UTC users
    Carbon::setTestNow(Carbon::parse('2026-10-08 09:30:00', 'UTC'));

    $flagged = firstSavingTodayReminderRow(skipReminder: true);
    $control = firstSavingTodayReminderRow(skipReminder: false);

    $this->artisan($command)
        ->expectsOutputToContain("Skipping saving #{$flagged->id}: no reminder for a first saving dated its creation day")
        ->assertSuccessful();

    Queue::assertPushed(SendSavingReminderJob::class, 1);
    expect(json_decode($control->fresh()->notification_statuses, true)['email']['processing'])->toBeTrue()
        ->and($flagged->fresh()->notification_statuses)->toBeNull()
        ->and($flagged->fresh()->notification_attempts)->toBeNull();
})->with([
    'in the 9 o\'clock hour' => 'app:send-saving-reminders',
    'with --force' => 'app:send-saving-reminders --force',
]);

it('never retries a flagged saving, while a failed neighbour is retried', function () {
    Queue::fake();
    config(['app.reminders_test_mode' => false]);
    Carbon::setTestNow(Carbon::parse('2026-10-08 09:30:00', 'UTC'));

    firstSavingTodayReminderRow(skipReminder: true);
    $this->artisan('app:send-saving-reminders')->assertSuccessful();

    $failed = firstSavingTodayReminderRow(skipReminder: false);
    $failed->forceFill([
        'notification_statuses' => json_encode(['email' => ['sent' => false, 'sent_at' => null, 'processing' => false]]),
        'notification_attempts' => json_encode(['email' => 1, 'sms' => 0, 'push' => 0]),
    ])->save();

    $this->artisan('app:retry-failed-reminders')->assertSuccessful();

    Queue::assertPushed(SendSavingReminderJob::class, 1);
    expect(json_decode($failed->fresh()->notification_statuses, true)['email']['processing'])->toBeTrue();
});

/**
 * A plan created today, 8 October 2026, whose first saving is today without a reminder.
 *
 * @param  array<int, string>  $pendingDates  The first is today
 */
function firstSavingTodayPlan(string $frequency, array $pendingDates, string $status = 'active'): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => User::factory()->create(['timezone' => 'UTC'])->id,
        'type' => 'scheduled',
        'status' => $status,
        'currency' => 'EUR',
        'selected_frequency' => $frequency,
        'starting_amount' => 0,
        'final_total' => 100 * count($pendingDates),
    ]);

    foreach (array_values($pendingDates) as $offset => $date) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'amount' => 100,
            'status' => 'pending',
            'archived' => false,
            'saving_date' => $date,
            'skip_reminder' => $date === '2026-10-08',
        ]);
    }

    return $piggyBank;
}

/**
 * The active pending rows' dates and flags, in date order.
 *
 * @return array<int, array{0: string, 1: bool}>
 */
function firstSavingTodayPendingRows(PiggyBank $piggyBank): array
{
    return $piggyBank->scheduledSavings()->where('status', 'pending')->active()->orderBy('saving_date')->get()
        ->map(fn (ScheduledSaving $saving) => [$saving->saving_date->toDateString(), $saving->skip_reminder])
        ->all();
}

it('keeps today, without a reminder, when the saving amount changes on the first day', function (string $frequency, array $pendingDates, array $expected) {
    $piggyBank = firstSavingTodayPlan($frequency, $pendingDates);

    firstSavingTodayReplan($piggyBank, 200);

    expect(firstSavingTodayPendingRows($piggyBank))->toBe($expected);
})->with([
    'daily' => ['days', ['2026-10-08', '2026-10-09', '2026-10-10', '2026-10-11'], [['2026-10-08', true], ['2026-10-09', false]]],
    // 8 October 2026 is a Thursday
    'weekly' => ['weeks', ['2026-10-08', '2026-10-15', '2026-10-22', '2026-10-29'], [['2026-10-08', true], ['2026-10-15', false]]],
]);

it('keeps today, without a reminder, when a plan paused on its first day resumes', function () {
    $piggyBank = firstSavingTodayPlan('days', ['2026-10-08', '2026-10-09', '2026-10-10'], status: 'paused');

    actingAs($piggyBank->user)->patch("/en/piggy-banks/{$piggyBank->id}/resume")->assertSuccessful();

    expect(firstSavingTodayPendingRows($piggyBank))->toBe([['2026-10-08', true], ['2026-10-09', false], ['2026-10-10', false]]);
});

it('gives the first saving its reminder once a resume moves it to a later day', function () {
    $piggyBank = firstSavingTodayPlan('days', ['2026-10-08', '2026-10-09', '2026-10-10'], status: 'paused');
    Carbon::setTestNow(Carbon::parse('2026-10-12 12:00:00', 'UTC'));

    actingAs($piggyBank->user)->patch("/en/piggy-banks/{$piggyBank->id}/resume")->assertSuccessful();

    expect(firstSavingTodayPendingRows($piggyBank))->toBe([['2026-10-13', false], ['2026-10-14', false], ['2026-10-15', false]]);
});

it('gives the first saving its reminder once a reminder-day change moves it to a later day', function () {
    $piggyBank = firstSavingTodayPlan('weeks', ['2026-10-08', '2026-10-15']);

    app(ReminderDayService::class)->updateReminderWeekday($piggyBank, 5);

    expect(firstSavingTodayPendingRows($piggyBank))->toBe([['2026-10-09', false], ['2026-10-16', false]]);
});

/**
 * Change the amount per saving the way "Change Your Plan" does (#573): the plan is worked
 * out first, then stored with its fingerprint.
 */
function firstSavingTodayReplan(PiggyBank $piggyBank, int $amount): void
{
    $service = app(ScheduleRecalculationService::class);

    $service->apply($piggyBank, ReplanMode::Amount, (string) $amount, $service->plan($piggyBank, ReplanMode::Amount, (string) $amount)->fingerprint());
}

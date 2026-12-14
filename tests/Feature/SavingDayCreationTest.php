<?php

use App\Http\Controllers\PiggyBankCreateController;
use App\Models\PiggyBank;
use App\Models\PiggyBankDraft;
use App\Models\User;
use Brick\Money\Money;
use Carbon\Carbon;
use Illuminate\Auth\Events\Registered;

use function Pest\Laravel\actingAs;

/**
 * A chosen saving day from step 3 through the summary page to the created piggy bank
 * (#233). Every test drives the real endpoints in the order the wizard calls them, so the
 * schedule is the one the summary page generated, not one seeded by hand. The clock starts
 * on Thursday 8 October 2026 at noon UTC.
 */
function savingDayStep1(string $strategy): array
{
    return [
        'chosen_strategy' => $strategy,
        'pick_date_step1' => [
            'name' => 'Saving day',
            'currency' => 'EUR',
            'price' => Money::of(1200, 'EUR'),
            'starting_amount' => null,
            'link' => null,
            'details' => null,
            'preview' => [],
        ],
    ];
}

/**
 * Pick-date step 3 for a 20 March 2027 target, then the frequency choice. Returns the
 * step 3 JSON.
 */
function pickDateStep3(array $savingDay, string $frequency): array
{
    $json = test()
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', [
            'purchase_date' => '2027-03-20',
            ...$savingDay,
        ])
        ->assertOk()
        ->json();

    test()->postJson('/create-piggy-bank/pick-date/store-frequency', ['frequency_type' => $frequency])->assertOk();

    return $json;
}

/**
 * Enter-amount step 3 at €100 a saving, then the submit the page's form makes. Returns the
 * step 3 JSON.
 */
function enterAmountStep3(array $savingDay, string $frequency): array
{
    $json = test()
        ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', [
            'saving_amount_whole' => 100,
            ...$savingDay,
        ])
        ->assertOk()
        ->json();

    test()->post('/en/create-piggy-bank/enter-saving-amount/process-step-3', [
        'selected_frequency' => $frequency,
        'saving_amount' => '100.00',
        'target_dates' => json_encode($json['options']),
        'weekday' => $savingDay['weekday'] ?? '',
        'day_of_month' => $savingDay['day_of_month'] ?? '',
    ])->assertSessionHasNoErrors();

    return $json;
}

/**
 * @return array<int, string>
 */
function createdSavingDates(PiggyBank $piggyBank): array
{
    return $piggyBank->scheduledSavings()->orderBy('saving_number')->pluck('saving_date')
        ->map(fn ($date) => Carbon::parse($date)->toDateString())
        ->all();
}

beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-10-08 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('creates a pick-date monthly schedule on the chosen day and keeps the day on the piggy bank', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(savingDayStep1('pick-date'));

    $step3 = pickDateStep3(['day_of_month' => 25], 'months');
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/pick-date/store')->assertRedirect();

    $piggyBank = PiggyBank::latest('id')->first();
    $dates = createdSavingDates($piggyBank);

    expect($dates[0])->toBe($step3['months']['first_saving']['date'])
        ->and(end($dates))->toBe($step3['months']['final_saving']['date'])
        ->and($dates)->toBe(['2026-10-25', '2026-11-25', '2026-12-25', '2027-01-25', '2027-02-25'])
        ->and($piggyBank->reminder_day_of_month)->toBe(25)
        ->and($piggyBank->reminder_weekday)->toBeNull();
});

it('creates an enter-amount weekly schedule on the chosen weekday and keeps the day on the piggy bank', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(savingDayStep1('enter-saving-amount'));

    $step3 = enterAmountStep3(['weekday' => 1], 'weeks');

    // The schedule table and the target date write the month in letters, not 10/12/2026
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk()
        ->assertSee('Oct 12, 2026')
        ->assertSee('December 28, 2026')
        ->assertDontSee('10/12/2026');

    // The calculation saved the typed input for refilling step 3, and creating forgets it
    expect(session()->has(PiggyBankCreateController::ENTER_AMOUNT_INPUT_SESSION_KEY))->toBeTrue();
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();
    expect(session()->has(PiggyBankCreateController::ENTER_AMOUNT_INPUT_SESSION_KEY))->toBeFalse();

    $piggyBank = PiggyBank::latest('id')->first();
    $dates = createdSavingDates($piggyBank);

    expect($dates)->toHaveCount(12)
        ->and($dates[0])->toBe($step3['first_savings']['weeks']['date'])
        ->and($dates[0])->toBe('2026-10-12')
        ->and(end($dates))->toBe($step3['options']['weeks']['target_date_raw'])
        ->and(collect($dates)->every(fn ($date) => Carbon::parse($date)->isMonday()))->toBeTrue()
        ->and($piggyBank->reminder_weekday)->toBe(1)
        ->and($piggyBank->reminder_day_of_month)->toBeNull();
});

/**
 * @param  array<int, string>  $dates
 * @return array<int, int>
 */
function savingDateGaps(array $dates): array
{
    $gaps = [];

    for ($index = 1; $index < count($dates); $index++) {
        $gaps[] = (int) Carbon::parse($dates[$index - 1])->diffInDays(Carbon::parse($dates[$index]));
    }

    return array_values(array_unique($gaps));
}

it('creates a pick-date every-two-weeks schedule on the chosen weekday, 14 days apart', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(savingDayStep1('pick-date'));

    $step3 = pickDateStep3(['weekday' => 1], 'two_weeks');
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/pick-date/store')->assertRedirect();

    $piggyBank = PiggyBank::latest('id')->first();
    $dates = createdSavingDates($piggyBank);

    // Every second Monday from 12 October to 15 March, five days before the target (#1092)
    expect($dates)->toHaveCount(12)
        ->and($dates[0])->toBe('2026-10-12')
        ->and($dates[0])->toBe($step3['two_weeks']['first_saving']['date'])
        ->and(end($dates))->toBe('2027-03-15')
        ->and(end($dates))->toBe($step3['two_weeks']['final_saving']['date'])
        ->and(savingDateGaps($dates))->toBe([14])
        ->and($piggyBank->selected_frequency)->toBe('two_weeks')
        ->and($piggyBank->reminder_weekday)->toBe(1)
        ->and($piggyBank->reminder_day_of_month)->toBeNull();
});

it('creates an enter-amount every-two-weeks schedule on the chosen weekday, 14 days apart', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(savingDayStep1('enter-saving-amount'));

    $step3 = enterAmountStep3(['weekday' => 1], 'two_weeks');
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $piggyBank = PiggyBank::latest('id')->first();
    $dates = createdSavingDates($piggyBank);

    expect($dates)->toHaveCount(12)
        ->and($dates[0])->toBe('2026-10-12')
        ->and($dates[0])->toBe($step3['first_savings']['two_weeks']['date'])
        ->and(end($dates))->toBe('2027-03-15')
        ->and(end($dates))->toBe($step3['options']['two_weeks']['target_date_raw'])
        ->and(savingDateGaps($dates))->toBe([14])
        ->and($piggyBank->selected_frequency)->toBe('two_weeks')
        ->and($piggyBank->reminder_weekday)->toBe(1)
        ->and($piggyBank->reminder_day_of_month)->toBeNull();
});

it('starts an every-two-weeks schedule tomorrow and stores no day when none was chosen', function (string $strategy) {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(savingDayStep1($strategy));

    $strategy === 'pick-date' ? pickDateStep3([], 'two_weeks') : enterAmountStep3([], 'two_weeks');
    $this->get("/en/create-piggy-bank/$strategy/show-summary")->assertOk();
    $this->post("/en/create-piggy-bank/$strategy/store")->assertRedirect();

    $piggyBank = PiggyBank::latest('id')->first();
    $dates = createdSavingDates($piggyBank);

    expect($dates[0])->toBe('2026-10-09')
        ->and(savingDateGaps($dates))->toBe([14])
        ->and($piggyBank->selected_frequency)->toBe('two_weeks')
        ->and($piggyBank->reminder_weekday)->toBeNull();
})->with(['pick-date', 'enter-saving-amount']);

it('refuses a frequency that is not a period type', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(savingDayStep1('pick-date'));

    $this->postJson('/create-piggy-bank/pick-date/store-frequency', ['frequency_type' => 'fortnights'])
        ->assertJsonValidationErrors('frequency_type');
});

it('keeps a chosen 31st on the last day of short months in the created schedule', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-15 12:00:00', 'UTC'));
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(savingDayStep1('enter-saving-amount'));

    $step3 = enterAmountStep3(['day_of_month' => 31], 'months');
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $dates = createdSavingDates(PiggyBank::latest('id')->first());

    expect(array_slice($dates, 0, 5))->toBe(['2026-11-30', '2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31'])
        ->and(end($dates))->toBe($step3['options']['months']['target_date_raw']);
});

it('ignores a day chosen for the other frequency', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(savingDayStep1('pick-date'));

    // A weekday was chosen, but the saver picked the monthly plan.
    pickDateStep3(['weekday' => 1], 'months');
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/pick-date/store')->assertRedirect();

    $piggyBank = PiggyBank::latest('id')->first();

    expect(createdSavingDates($piggyBank)[0])->toBe('2026-10-09')
        ->and($piggyBank->reminder_weekday)->toBeNull()
        ->and($piggyBank->reminder_day_of_month)->toBeNull();
});

it('starts tomorrow and stores no day when none was chosen', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(savingDayStep1('pick-date'));

    pickDateStep3([], 'months');
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/pick-date/store')->assertRedirect();

    $piggyBank = PiggyBank::latest('id')->first();

    expect(createdSavingDates($piggyBank)[0])->toBe('2026-10-09')
        ->and($piggyBank->reminder_day_of_month)->toBeNull()
        ->and($piggyBank->reminder_weekday)->toBeNull();
});

it('shows a guest the same first saving on the summary as on step 3', function () {
    // 22:00 UTC on 8 October is 01:00 on 9 October in Istanbul. The 9th is the guest's own
    // today, so it means November; on the UTC date it would have meant tomorrow.
    Carbon::setTestNow(Carbon::parse('2026-10-08 22:00:00', 'UTC'));
    $this->withSession(savingDayStep1('pick-date'));

    $step3 = pickDateStep3(['day_of_month' => 9, 'timezone' => 'Europe/Istanbul'], 'months');
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();

    expect($step3['months']['first_saving']['date'])->toBe('2026-11-09')
        ->and(session('payment_schedule')[0]['date'])->toBe('2026-11-09');
});

it('carries a guest enter-amount draft with a chosen day through saving, claiming and resuming', function () {
    // A guest on enter-amount: monthly on the 3rd, through the summary, saved as a guest draft
    $this->withSession(savingDayStep1('enter-saving-amount'));
    enterAmountStep3(['day_of_month' => 3], 'months');
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();

    expect(session()->has(PiggyBankCreateController::ENTER_AMOUNT_INPUT_SESSION_KEY))->toBeTrue();

    $this->post('/en/draft-piggy-banks/guest-store', ['email' => 'test-user-2@akluma.com'])->assertRedirect();

    $draft = PiggyBankDraft::where('email', 'test-user-2@akluma.com')->first();

    expect($draft)->not->toBeNull()
        ->and($draft->user_id)->toBeNull()
        ->and($draft->step3_data['day_of_month'])->toBe(3)
        ->and($draft->step3_data['saving_amount']['amount'])->toBe('100.00')
        ->and(session()->has(PiggyBankCreateController::ENTER_AMOUNT_INPUT_SESSION_KEY))->toBeFalse()
        ->and(session()->has('enter_saving_amount_step3'))->toBeFalse();

    // Registering with the same email claims it
    $user = User::factory()->create(['email' => 'test-user-2@akluma.com', 'timezone' => 'UTC']);
    event(new Registered($user));

    expect($draft->fresh()->user_id)->toBe($user->id);

    // Resumed after 3 December has passed: the schedule starts on 3 January
    Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00', 'UTC'));
    actingAs($user);

    $this->post("/en/draft-piggy-banks/{$draft->id}/resume")->assertRedirect();
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $piggyBank = PiggyBank::latest('id')->first();

    expect($piggyBank->user_id)->toBe($user->id)
        ->and(createdSavingDates($piggyBank)[0])->toBe('2027-01-03')
        ->and($piggyBank->reminder_day_of_month)->toBe(3);
});

it('starts a draft resumed on a later day on the chosen day after the resume', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    actingAs($user)->withSession(savingDayStep1('pick-date'));

    pickDateStep3(['day_of_month' => 25], 'months');
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $this->post('/en/draft-piggy-banks/store')->assertRedirect();

    $draft = PiggyBankDraft::where('user_id', $user->id)->latest('id')->first();
    expect($draft->step3_data['day_of_month'])->toBe(25);

    // Resumed after 25 November has passed: the schedule starts on 25 December.
    Carbon::setTestNow(Carbon::parse('2026-11-27 12:00:00', 'UTC'));

    $this->post("/en/draft-piggy-banks/{$draft->id}/resume")->assertRedirect();
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/pick-date/store')->assertRedirect();

    $piggyBank = PiggyBank::latest('id')->first();

    expect(createdSavingDates($piggyBank)[0])->toBe('2026-12-25')
        ->and($piggyBank->reminder_day_of_month)->toBe(25);
});

/**
 * Step 1 with a first saving date (#887), stored as the plain Y-m-d string step 1 keeps.
 */
function savingDayStep1WithStartDate(string $strategy, string $startDate): array
{
    $step1 = savingDayStep1($strategy);
    $step1['pick_date_step1']['start_date'] = $startDate;

    return $step1;
}

it('carries a first saving date through a guest draft, claiming and resuming', function () {
    $this->withSession(savingDayStep1WithStartDate('enter-saving-amount', '2027-03-01'));
    enterAmountStep3([], 'weeks');
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();
    $this->post('/en/draft-piggy-banks/guest-store', ['email' => 'test-user-4@akluma.com'])->assertRedirect();

    $draft = PiggyBankDraft::where('email', 'test-user-4@akluma.com')->first();

    expect($draft->step1_data['start_date'])->toBe('2027-03-01');

    $user = User::factory()->create(['email' => 'test-user-4@akluma.com', 'timezone' => 'UTC']);
    event(new Registered($user));

    expect($draft->fresh()->user_id)->toBe($user->id);

    // Resumed before the first saving date: the schedule still starts on it
    Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00', 'UTC'));
    actingAs($user);

    $this->post("/en/draft-piggy-banks/{$draft->id}/resume")->assertRedirect();

    expect(session('pick_date_step1.start_date'))->toBe('2027-03-01');

    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')
        ->assertOk()
        ->assertDontSee('The first saving date you picked has passed');
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    expect(createdSavingDates(PiggyBank::latest('id')->first())[0])->toBe('2027-03-01');
});

it('starts a draft resumed after its first saving date on the day it was resumed, with the notice', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    actingAs($user)->withSession(savingDayStep1WithStartDate('pick-date', '2026-11-02'));

    pickDateStep3([], 'weeks');
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $this->post('/en/draft-piggy-banks/store')->assertRedirect();

    $draft = PiggyBankDraft::where('user_id', $user->id)->latest('id')->first();

    expect($draft->step1_data['start_date'])->toBe('2026-11-02');

    // Resumed on 10 November, after the first saving date has passed
    Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00', 'UTC'));

    $this->post("/en/draft-piggy-banks/{$draft->id}/resume")->assertRedirect();
    $this->get('/en/create-piggy-bank/pick-date/show-summary')
        ->assertOk()
        ->assertSee('Your plan now starts today, the day you came back to it.')
        ->assertSee("You won't get a reminder email for today's saving.");
    $this->post('/en/create-piggy-bank/pick-date/store')->assertRedirect();

    expect(createdSavingDates(PiggyBank::latest('id')->first())[0])->toBe('2026-11-10');
});

it('keeps a guest\'s first saving date through signing in from the summary', function () {
    $this->withSession(savingDayStep1WithStartDate('pick-date', '2027-03-01'));
    pickDateStep3([], 'months');
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();

    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $this->post('/en/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();

    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/pick-date/store')->assertRedirect();

    $piggyBank = PiggyBank::latest('id')->first();

    expect($piggyBank->user_id)->toBe($user->id)
        ->and(createdSavingDates($piggyBank)[0])->toBe('2027-03-01');
});

it('shows each saving weekday under its date on both summary pages', function (string $strategy, string $summaryUrl) {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(savingDayStep1($strategy));

    $strategy === 'pick-date'
        ? pickDateStep3(['weekday' => 3], 'weeks')
        : enterAmountStep3(['weekday' => 3], 'weeks');

    // Wednesday 14 October 2026 is the first Wednesday after Thursday 8 October
    $this->get($summaryUrl)->assertOk()
        ->assertSeeInOrder(['Oct 14, 2026', 'Wednesday', 'Oct 21, 2026', 'Wednesday'])
        ->assertDontSee('Thursday');
})->with([
    'pick date' => ['pick-date', '/en/create-piggy-bank/pick-date/show-summary'],
    'enter amount' => ['enter-saving-amount', '/en/create-piggy-bank/enter-saving-amount/show-summary'],
]);

it('writes the weekday in the page language on the summary', function () {
    app()->setLocale('fr');
    actingAs(User::factory()->create(['timezone' => 'UTC', 'language' => 'fr']))->withSession(savingDayStep1('enter-saving-amount'));

    enterAmountStep3(['weekday' => 3], 'weeks');

    $this->get('/fr/creer-tirelire/saisir-montant-epargne/afficher-resume')->assertOk()->assertSee('mercredi');
});

it('names an every-two-weeks plan on both summaries, with no income share and no income hint', function (string $strategy) {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(savingDayStep1($strategy));

    $strategy === 'pick-date' ? pickDateStep3([], 'two_weeks') : enterAmountStep3([], 'two_weeks');

    $this->get("/en/create-piggy-bank/$strategy/show-summary")->assertOk()
        ->assertSee('Every 2 weeks')
        ->assertDontSee('Two_weeks')
        ->assertDontSee('Share of your')
        ->assertDontSee('as a share of your income');
})->with(['pick-date', 'enter-saving-amount']);

it('names an every-two-weeks plan in the page language on the summary', function () {
    app()->setLocale('fr');
    actingAs(User::factory()->create(['timezone' => 'UTC', 'language' => 'fr']))->withSession(savingDayStep1('enter-saving-amount'));

    enterAmountStep3([], 'two_weeks');

    $this->get('/fr/creer-tirelire/saisir-montant-epargne/afficher-resume')->assertOk()->assertSee('Toutes les 2 semaines');
});

it('names an every-two-weeks plan on the draft list and the draft page', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    actingAs($user)->withSession(savingDayStep1('pick-date'));

    pickDateStep3(['weekday' => 1], 'two_weeks');
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $this->post('/en/draft-piggy-banks/store')->assertRedirect();

    $draft = PiggyBankDraft::where('user_id', $user->id)->latest('id')->first();

    expect($draft->frequency)->toBe('two_weeks')
        ->and($draft->step3_data['weekday'])->toBe(1);

    $this->get('/en/draft-piggy-banks')->assertOk()->assertSee('Every 2 weeks');
    $this->get("/en/draft-piggy-banks/{$draft->id}")->assertOk()->assertSee('Every 2 weeks');
});

it('names an every-two-weeks plan on the page a guest sees after saving a draft', function () {
    $this->withSession(savingDayStep1('enter-saving-amount'));
    enterAmountStep3([], 'two_weeks');
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();

    $this->followingRedirects()
        ->post('/en/draft-piggy-banks/guest-store', ['email' => 'test-user-1@akluma.com'])
        ->assertOk()
        ->assertSee('Every 2 weeks');
});

it('names an every-two-weeks plan on its detail page and shows no income share anywhere', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(savingDayStep1('enter-saving-amount'));

    enterAmountStep3(['weekday' => 1], 'two_weeks');
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $piggyBank = PiggyBank::latest('id')->first();

    $this->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()
        ->assertSee('every 2 weeks')
        ->assertDontSee('two_weeks</p>', false)
        ->assertDontSee('Share of your')
        ->assertDontSee('as a share of your income');

    $this->get('/en/piggy-banks')->assertOk()
        ->assertDontSee('Share of your')
        ->assertDontSee('as a share of your income');
});

<?php

use App\Http\Controllers\PiggyBankCreateController;
use App\Models\PiggyBank;
use App\Models\PiggyBankDraft;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/**
 * A plan shown in one tab while step 1 is changed in another (#887). Every test drives the
 * real endpoints in the order the two tabs sent them: tab A reaches the summary, tab B
 * submits a changed step 1 and stops on step 2, then tab A refreshes or clicks Create.
 * Before the fix Create joined tab B's step 1 to tab A's schedule, which stored a €500
 * starting deposit beside twelve €100 savings for a €1,200 goal. The clock is frozen on
 * Thursday 8 October 2026 at noon UTC.
 */
const STALE_PLAN_NOTICE = 'We updated these plans with your latest details. Pick one to continue.';

function stalePlanStep1(array $overrides = []): array
{
    return [
        'name' => 'Stale plan',
        'price_whole' => '1200',
        'price_cents' => '00',
        'currency' => 'EUR',
        ...$overrides,
    ];
}

/**
 * Tab A: step 1, the strategy, step 3 with a €100 monthly plan (or a pick-date target),
 * and the summary.
 */
function stalePlanReachSummary(string $strategy, array $step1 = []): void
{
    test()->post('/en/create-piggy-bank/step-2', stalePlanStep1($step1))->assertSessionHasNoErrors();
    test()->post('/en/create-piggy-bank/choose-strategy', ['strategy' => $strategy]);
    session()->put('chosen_strategy', $strategy);

    if ($strategy === 'enter-saving-amount') {
        $json = test()
            ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', ['saving_amount_whole' => 100])
            ->assertOk()
            ->json();

        test()->post('/en/create-piggy-bank/enter-saving-amount/process-step-3', [
            'selected_frequency' => 'months',
            'saving_amount' => '100.00',
            'target_dates' => json_encode($json['options']),
            'weekday' => '',
            'day_of_month' => '',
        ])->assertSessionHasNoErrors();
    } else {
        test()->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => '2027-10-01'])
            ->assertOk();
        test()->postJson('/create-piggy-bank/pick-date/store-frequency', ['frequency_type' => 'months'])->assertOk();
    }

    test()->get("/en/create-piggy-bank/{$strategy}/show-summary")->assertOk();
}

function stalePlanStep3Url(string $strategy): string
{
    return "/en/create-piggy-bank/{$strategy}/step-3";
}

beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-10-08 12:00:00', 'UTC'));
    actingAs(User::factory()->create(['timezone' => 'UTC', 'language' => 'en']));
});

afterEach(function () {
    Carbon::setTestNow();
});

dataset('plan inputs', [
    'amount' => [['price_whole' => '2400']],
    'starting amount' => [['starting_amount_whole' => '500', 'starting_amount_cents' => '00']],
    'currency' => [['currency' => 'USD']],
    'first saving date' => [['start_date' => '2027-03-01']],
]);

dataset('strategies', ['enter-saving-amount', 'pick-date']);

it('sends a stale Create back to step 3 and stores nothing', function (string $strategy, array $change) {
    stalePlanReachSummary($strategy);

    // Tab B changes step 1 and stops on step 2
    $this->post('/en/create-piggy-bank/step-2', stalePlanStep1($change))->assertSessionHasNoErrors();

    // Tab A clicks Create on the old summary
    $this->post("/en/create-piggy-bank/{$strategy}/store")
        ->assertRedirect(stalePlanStep3Url($strategy))
        ->assertSessionHas(PiggyBankCreateController::PLAN_NOTICE_SESSION_KEY, STALE_PLAN_NOTICE);

    expect(PiggyBank::count())->toBe(0);
})->with('strategies')->with('plan inputs');

it('sends a refreshed stale summary back to step 3', function (string $strategy, array $change) {
    stalePlanReachSummary($strategy);
    $this->post('/en/create-piggy-bank/step-2', stalePlanStep1($change))->assertSessionHasNoErrors();

    $this->get("/en/create-piggy-bank/{$strategy}/show-summary")
        ->assertRedirect(stalePlanStep3Url($strategy));

    $this->get(stalePlanStep3Url($strategy))->assertOk()->assertSee(STALE_PLAN_NOTICE);
})->with('strategies')->with('plan inputs');

it('keeps the plan when only the name, link or details change', function (string $strategy) {
    stalePlanReachSummary($strategy);

    $this->post('/en/create-piggy-bank/step-2', stalePlanStep1(['name' => 'Renamed', 'details' => 'New details']))
        ->assertSessionHasNoErrors();

    $this->get("/en/create-piggy-bank/{$strategy}/show-summary")->assertOk();
    $this->post("/en/create-piggy-bank/{$strategy}/store")->assertRedirect();

    $piggyBank = PiggyBank::sole();

    expect($piggyBank->name)->toBe('Renamed')
        ->and($piggyBank->details)->toBe('New details')
        ->and((float) $piggyBank->final_total)->toBe(1200.0);
})->with('strategies');

it('keeps the plan when step 1 is submitted again unchanged', function (string $strategy) {
    stalePlanReachSummary($strategy);

    $this->post('/en/create-piggy-bank/step-2', stalePlanStep1())->assertSessionHasNoErrors();
    $this->post("/en/create-piggy-bank/{$strategy}/store")->assertRedirect();

    expect(PiggyBank::count())->toBe(1);
})->with('strategies');

it('keeps what the saver typed at step 3 so the page refills it', function () {
    stalePlanReachSummary('pick-date');
    $this->post('/en/create-piggy-bank/step-2', stalePlanStep1(['price_whole' => '2400']));

    expect(session('pick_date_step3.date'))->toBe('2027-10-01')
        ->and(session('pick_date_step3.selected_frequency'))->toBeNull();

    stalePlanReachSummary('enter-saving-amount');
    $this->post('/en/create-piggy-bank/step-2', stalePlanStep1(['price_whole' => '3600']));

    expect(session(PiggyBankCreateController::ENTER_AMOUNT_INPUT_SESSION_KEY)['saving_amount_whole'])->toBe('100')
        ->and(session()->has('enter_saving_amount_step3'))->toBeFalse();
});

it('creates a consistent piggy bank once the saver picks a plan again', function () {
    stalePlanReachSummary('enter-saving-amount');
    $this->post('/en/create-piggy-bank/step-2', stalePlanStep1(['starting_amount_whole' => '500', 'starting_amount_cents' => '00']));
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect(stalePlanStep3Url('enter-saving-amount'));

    // Step 3 again: €700 to go at €100 is seven savings
    $json = $this->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', ['saving_amount_whole' => 100])->json();
    $this->post('/en/create-piggy-bank/enter-saving-amount/process-step-3', [
        'selected_frequency' => 'months',
        'saving_amount' => '100.00',
        'target_dates' => json_encode($json['options']),
        'weekday' => '',
        'day_of_month' => '',
    ]);
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk()->assertDontSee(STALE_PLAN_NOTICE);
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $piggyBank = PiggyBank::sole();
    $scheduled = $piggyBank->scheduledSavings()->sum('amount');

    expect((float) $piggyBank->starting_amount)->toBe(500.0)
        ->and((float) $piggyBank->final_total)->toBe(1200.0)
        ->and((float) $scheduled)->toBe(700.0);
});

it('still warns about a duplicate after a real Create', function () {
    stalePlanReachSummary('enter-saving-amount');
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $this->post('/en/create-piggy-bank/enter-saving-amount/store')
        ->assertRedirect(localizedRoute('localized.piggy-banks.index'))
        ->assertSessionHas('warning');

    expect(PiggyBank::count())->toBe(1);
});

it('keeps the #766 notice when no card was picked for another reason', function () {
    stalePlanReachSummary('pick-date');

    // Step 3 recalculated in another tab, which forgets the picked card
    $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => '2027-10-01']);

    $this->post('/en/create-piggy-bank/pick-date/store')
        ->assertSessionHas(PiggyBankCreateController::PLAN_NOTICE_SESSION_KEY, 'Choose a saving plan to continue.');
});

it('sends a stale Save as Draft back to step 3 and stores no draft', function (string $strategy) {
    stalePlanReachSummary($strategy);
    $this->post('/en/create-piggy-bank/step-2', stalePlanStep1(['starting_amount_whole' => '500', 'starting_amount_cents' => '00']));

    $this->post('/en/draft-piggy-banks/store')
        ->assertRedirect(stalePlanStep3Url($strategy))
        ->assertSessionHas(PiggyBankCreateController::PLAN_NOTICE_SESSION_KEY, STALE_PLAN_NOTICE);

    expect(PiggyBankDraft::count())->toBe(0);
})->with('strategies');

it('sends a guest\'s stale Save as Draft back to step 3 and keeps the typed email', function (string $strategy) {
    auth()->logout();
    stalePlanReachSummary($strategy);
    $this->post('/en/create-piggy-bank/step-2', stalePlanStep1(['price_whole' => '2400']));

    $this->post('/en/draft-piggy-banks/guest-store', ['email' => 'test-user-5@akluma.com'])
        ->assertRedirect(stalePlanStep3Url($strategy))
        ->assertSessionHasInput('email', 'test-user-5@akluma.com');

    expect(PiggyBankDraft::count())->toBe(0);
})->with('strategies');

it('saves a draft from an up to date plan as before', function (string $strategy) {
    stalePlanReachSummary($strategy);

    $this->post('/en/draft-piggy-banks/store')->assertRedirect();

    expect(PiggyBankDraft::count())->toBe(1);
})->with('strategies');

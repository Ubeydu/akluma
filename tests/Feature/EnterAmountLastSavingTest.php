<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankDraft;
use App\Models\User;
use Brick\Money\Money;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/**
 * An Enter Amount plan ends on a smaller (or folded) last saving instead of overshooting the
 * target (#1079). Every test drives the real endpoints in the order the wizard calls them,
 * so the rows are the ones the summary generated, not ones seeded by hand.
 */
function lastSavingStep1(int $price, int $starting): array
{
    return [
        'chosen_strategy' => 'enter-saving-amount',
        'pick_date_step1' => [
            'name' => 'Last saving',
            'currency' => 'EUR',
            'price' => Money::of($price, 'EUR'),
            'starting_amount' => $starting ? Money::of($starting, 'EUR') : null,
            'link' => null,
            'details' => null,
            'preview' => [],
        ],
    ];
}

/**
 * Step 3 at the given amount, the submit the page's form makes, and the summary.
 */
function lastSavingThroughSummary(string $whole, string $cents): void
{
    $options = test()
        ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', [
            'saving_amount_whole' => $whole,
            'saving_amount_cents' => $cents,
        ])
        ->assertOk()
        ->json('options');

    test()->post('/en/create-piggy-bank/enter-saving-amount/process-step-3', [
        'selected_frequency' => 'days',
        'saving_amount' => "{$whole}.{$cents}",
        'target_dates' => json_encode($options),
    ])->assertSessionHasNoErrors();

    test()->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();
}

/**
 * @return array<int, string>
 */
function lastSavingRowAmounts(PiggyBank $piggyBank): array
{
    return $piggyBank->scheduledSavings()->orderBy('saving_number')->pluck('amount')
        ->map(fn ($amount) => number_format((float) $amount, 2, '.', ''))
        ->all();
}

beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-11-16 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('creates six savings of the amount and a smaller seventh, summing to the target', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    actingAs($user)->withSession(lastSavingStep1(1500, 200));

    lastSavingThroughSummary('200', '00');

    expect(array_map(fn ($row) => (string) $row['amount']->getAmount(), session('payment_schedule')))
        ->toBe(['200.00', '200.00', '200.00', '200.00', '200.00', '200.00', '100.00']);

    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $piggyBank = PiggyBank::where('user_id', $user->id)->sole();

    expect(lastSavingRowAmounts($piggyBank))
        ->toBe(['200.00', '200.00', '200.00', '200.00', '200.00', '200.00', '100.00'])
        ->and((float) $piggyBank->scheduledSavings()->sum('amount'))->toBe(1300.0)
        ->and($piggyBank->final_total)->toBe(1500.0);
});

it('folds a leftover under a quarter of the amount into the last saving', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    actingAs($user)->withSession(lastSavingStep1(1300, 0));

    lastSavingThroughSummary('433', '33');
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $piggyBank = PiggyBank::where('user_id', $user->id)->sole();

    expect(lastSavingRowAmounts($piggyBank))->toBe(['433.33', '433.33', '433.34'])
        ->and($piggyBank->final_total)->toBe(1300.0);
});

it('keeps equal savings when the amount divides the target', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    actingAs($user)->withSession(lastSavingStep1(1200, 0));

    lastSavingThroughSummary('200', '00');
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $piggyBank = PiggyBank::where('user_id', $user->id)->sole();

    expect(lastSavingRowAmounts($piggyBank))->toBe(array_fill(0, 6, '200.00'))
        ->and($piggyBank->final_total)->toBe(1200.0);
});

it('keeps the smaller last saving through a saved and resumed draft', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    actingAs($user)->withSession(lastSavingStep1(1500, 200));

    lastSavingThroughSummary('200', '00');
    $this->post('/en/draft-piggy-banks/store')->assertRedirect();

    $draft = PiggyBankDraft::where('user_id', $user->id)->sole();

    $this->post("/en/draft-piggy-banks/{$draft->id}/resume")->assertRedirect();
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $piggyBank = PiggyBank::where('user_id', $user->id)->sole();

    expect(lastSavingRowAmounts($piggyBank))
        ->toBe(['200.00', '200.00', '200.00', '200.00', '200.00', '200.00', '100.00'])
        ->and($piggyBank->final_total)->toBe(1500.0);
});

it('creates the plan a draft saved before the change showed, extra included', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    actingAs($user)->withSession(lastSavingStep1(1500, 200));

    lastSavingThroughSummary('200', '00');
    $this->post('/en/draft-piggy-banks/store')->assertRedirect();

    // Rewrite the stored option into the shape drafts had before #1079: seven full savings,
    // a total of 1,400 and no last saving.
    $draft = PiggyBankDraft::where('user_id', $user->id)->sole();
    $step3 = $draft->step3_data;
    unset($step3['target_dates']['days']['last_saving_amount']);
    $step3['target_dates']['days']['total_amount']['amount'] = ['amount' => '1400.00', 'currency' => 'EUR'];
    $step3['target_dates']['days']['extra_savings']['amount'] = ['amount' => '100.00', 'currency' => 'EUR'];
    $draft->update(['step3_data' => $step3]);

    $this->post("/en/draft-piggy-banks/{$draft->id}/resume")->assertRedirect();
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $piggyBank = PiggyBank::where('user_id', $user->id)->sole();

    expect(lastSavingRowAmounts($piggyBank))->toBe(array_fill(0, 7, '200.00'))
        ->and($piggyBank->final_total)->toBe(1600.0);
});

it('keeps the smaller last saving for a guest who logs in from the summary to create', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $this->withSession(lastSavingStep1(1500, 200));

    lastSavingThroughSummary('200', '00');
    $this->assertGuest();

    $this->post('/en/create-piggy-bank/scheduled/stash', ['redirect_to' => 'login'])
        ->assertRedirect(localizedRoute('localized.login'));

    $this->post('/en/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(localizedRoute('localized.create-piggy-bank.enter-saving-amount.show-summary', [], 'en'));

    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $piggyBank = PiggyBank::where('user_id', $user->id)->sole();

    expect(lastSavingRowAmounts($piggyBank))
        ->toBe(['200.00', '200.00', '200.00', '200.00', '200.00', '200.00', '100.00'])
        ->and($piggyBank->final_total)->toBe(1500.0);
});

it('shows no Extra Savings row on the summary or the draft page of a plan that reaches its target', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    actingAs($user)->withSession(lastSavingStep1(1500, 200));

    lastSavingThroughSummary('200', '00');

    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')
        ->assertOk()
        ->assertSee('€1,300.00')
        ->assertDontSee('Extra Savings');

    $this->post('/en/draft-piggy-banks/store')->assertRedirect();
    $draft = PiggyBankDraft::where('user_id', $user->id)->sole();

    $this->get("/en/draft-piggy-banks/{$draft->id}")
        ->assertOk()
        ->assertDontSee('Extra Savings');
});

it('still shows the Extra Savings row for a draft saved before the change', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    actingAs($user)->withSession(lastSavingStep1(1500, 200));

    lastSavingThroughSummary('200', '00');
    $this->post('/en/draft-piggy-banks/store')->assertRedirect();

    $draft = PiggyBankDraft::where('user_id', $user->id)->sole();
    $step3 = $draft->step3_data;
    unset($step3['target_dates']['days']['last_saving_amount']);
    $step3['target_dates']['days']['total_amount']['amount'] = ['amount' => '1400.00', 'currency' => 'EUR'];
    $draft->update(['step3_data' => $step3]);

    $this->get("/en/draft-piggy-banks/{$draft->id}")
        ->assertOk()
        ->assertSee('Extra Savings')
        ->assertSee('€100.00');

    $this->post("/en/draft-piggy-banks/{$draft->id}/resume")->assertRedirect();

    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')
        ->assertOk()
        ->assertSee('Extra Savings')
        ->assertSee('€100.00');
});

it('keeps the Extra Savings row on a pick-date draft', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    actingAs($user)->withSession([...lastSavingStep1(1200, 0), 'chosen_strategy' => 'pick-date']);

    $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => '2027-03-20'])
        ->assertOk();
    $this->postJson('/create-piggy-bank/pick-date/store-frequency', ['frequency_type' => 'months'])->assertOk();
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $this->post('/en/draft-piggy-banks/store')->assertRedirect();

    $draft = PiggyBankDraft::where('user_id', $user->id)->sole();

    $this->get("/en/draft-piggy-banks/{$draft->id}")
        ->assertOk()
        ->assertSee('Extra Savings');
});

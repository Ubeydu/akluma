<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankDraft;
use App\Models\User;
use Brick\Money\Money;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/**
 * A summary page served from the browser's cache after step 3 changed the session (#766).
 * Every test drives the real endpoints in the order the browser sent them: step 3
 * recalculates whenever it is shown, so going Previous from the summary is one more
 * calculation, and going Back to the cached summary sends no request at all. The clock is
 * frozen on Thursday 8 October 2026 at noon UTC; the goal is €1,200 by 20 March 2027.
 */
const STALE_SUMMARY_URL = '/en/create-piggy-bank/pick-date/show-summary';
const STALE_STEP3_URL = '/en/create-piggy-bank/pick-date/step-3';
const STALE_STORE_URL = '/en/create-piggy-bank/pick-date/store';

function staleSummaryStep1(): array
{
    return [
        'chosen_strategy' => 'pick-date',
        'pick_date_step1' => [
            'name' => 'Stale summary',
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
 * The calculation step 3 runs each time it is shown with a date filled in.
 */
function staleSummaryCalculate(): array
{
    return test()
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => '2027-03-20'])
        ->assertOk()
        ->json();
}

function staleSummaryPickCard(string $frequency): void
{
    test()->postJson('/create-piggy-bank/pick-date/store-frequency', ['frequency_type' => $frequency])->assertOk();
}

/**
 * Step 3 with the monthly card, then Next to the summary, which builds the six €200 rows.
 */
function staleSummaryMonthlySummary(): void
{
    staleSummaryCalculate();
    staleSummaryPickCard('months');
    test()->get(STALE_SUMMARY_URL)->assertOk()->assertSee('€200.00');
}

beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-10-08 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('sends the saver to step 3 when the summary is loaded after Previous with no card picked', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(staleSummaryStep1());

    staleSummaryMonthlySummary();
    staleSummaryCalculate();

    $this->get(STALE_SUMMARY_URL)->assertRedirect(STALE_STEP3_URL);
    $this->get(STALE_STEP3_URL)->assertOk()->assertSee('Choose a saving plan to continue.');
});

it('creates nothing and sends the saver to step 3 when Create is clicked after Previous with no card picked', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(staleSummaryStep1());

    staleSummaryMonthlySummary();
    staleSummaryCalculate();

    $this->post(STALE_STORE_URL)->assertRedirect(STALE_STEP3_URL);

    expect(PiggyBank::count())->toBe(0);
    $this->get(STALE_STEP3_URL)->assertOk()->assertSee('Choose a saving plan to continue.');
});

it('shows the changed plan instead of saving a mix when another card was picked after the summary', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(staleSummaryStep1());

    staleSummaryMonthlySummary();
    $step3 = staleSummaryCalculate();
    staleSummaryPickCard('weeks');

    // Create from the cached monthly summary
    $this->post(STALE_STORE_URL)->assertRedirect(STALE_SUMMARY_URL);
    expect(PiggyBank::count())->toBe(0);

    $weekly = $step3['weeks']['amount']['formatted_value'];
    $this->get(STALE_SUMMARY_URL)->assertOk()
        ->assertSee('Your plan changed. Check it and create again.')
        ->assertSee($weekly);

    $this->post(STALE_STORE_URL)->assertRedirect();

    $piggyBank = PiggyBank::sole();
    $amounts = $piggyBank->scheduledSavings()->pluck('amount')->map(fn ($amount) => (float) $amount)->unique()->all();

    expect($piggyBank->selected_frequency)->toBe('weeks')
        ->and($piggyBank->scheduledSavings()->count())->toBe($step3['weeks']['frequency'])
        ->and($amounts)->toBe([(float) $step3['weeks']['amount']['amount']['amount']]);
});

it('creates the summary plan at once when nothing changed after the summary', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(staleSummaryStep1());

    staleSummaryMonthlySummary();

    $this->post(STALE_STORE_URL)->assertRedirect()->assertSessionMissing('warning');

    $piggyBank = PiggyBank::sole();

    expect($piggyBank->selected_frequency)->toBe('months')
        ->and($piggyBank->scheduledSavings()->count())->toBe(6);
});

it('saves no draft and sends the saver to step 3 when Save as Draft is clicked after Previous with no card picked', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(staleSummaryStep1());

    staleSummaryMonthlySummary();
    staleSummaryCalculate();

    $this->post('/en/draft-piggy-banks/store')->assertRedirect(STALE_STEP3_URL);

    expect(PiggyBankDraft::count())->toBe(0);
});

it('saves no mixed draft when another card was picked after the summary', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))->withSession(staleSummaryStep1());

    staleSummaryMonthlySummary();
    staleSummaryCalculate();
    staleSummaryPickCard('weeks');

    $this->post('/en/draft-piggy-banks/store')->assertRedirect(STALE_SUMMARY_URL);

    expect(PiggyBankDraft::count())->toBe(0);
    $this->get(STALE_SUMMARY_URL)->assertOk()->assertSee('Your plan changed. Check it and create again.');
});

it('sends a guest to step 3 instead of back to step 1 when their draft has no card picked', function () {
    $this->withSession(staleSummaryStep1());

    staleSummaryMonthlySummary();
    staleSummaryCalculate();

    $this->post('/en/draft-piggy-banks/guest-store', ['email' => 'test-user-3@akluma.com'])
        ->assertRedirect(STALE_STEP3_URL);

    expect(PiggyBankDraft::count())->toBe(0);
});

it('shows a guest the changed plan with their email still filled in instead of saving a mixed draft', function () {
    $this->withSession(staleSummaryStep1());

    staleSummaryMonthlySummary();
    staleSummaryCalculate();
    staleSummaryPickCard('weeks');

    $this->post('/en/draft-piggy-banks/guest-store', ['email' => 'test-user-3@akluma.com'])
        ->assertRedirect(STALE_SUMMARY_URL);

    expect(PiggyBankDraft::count())->toBe(0);
    $this->get(STALE_SUMMARY_URL)->assertOk()
        ->assertSee('Your plan changed. Check it and create again.')
        ->assertSee('value="test-user-3@akluma.com"', false);
});

it('sends a guest to step 3 instead of an error page when their email is refused after Previous', function () {
    $this->withSession(staleSummaryStep1());

    staleSummaryMonthlySummary();
    staleSummaryCalculate();

    // example.com publishes no mail server, so email:rfc,dns refuses it and sends the guest back
    $this->from(STALE_SUMMARY_URL)
        ->post('/en/draft-piggy-banks/guest-store', ['email' => 'guest766@example.com'])
        ->assertRedirect(STALE_SUMMARY_URL)
        ->assertSessionHasErrors('email');

    $this->get(STALE_SUMMARY_URL)->assertRedirect(STALE_STEP3_URL);
});

it('refuses to store a frequency whose calculation has no amount', function () {
    $this->withSession(staleSummaryStep1() + [
        'pick_date_step3' => [
            'date' => '2027-03-20',
            'calculations' => [
                'days' => ['amount' => null, 'frequency' => 0, 'message' => null],
            ],
        ],
    ]);

    $this->postJson('/create-piggy-bank/pick-date/store-frequency', ['frequency_type' => 'days'])
        ->assertBadRequest()
        ->assertJson(['error' => 'No saving plan for this frequency']);

    expect(session('pick_date_step3'))->not->toHaveKey('selected_frequency');
});

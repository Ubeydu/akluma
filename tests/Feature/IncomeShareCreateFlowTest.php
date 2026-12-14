<?php

use App\Models\PiggyBankDraft;
use App\Models\User;
use App\Models\UserIncome;
use Brick\Money\Money;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * The pick-date step-3 endpoint (#76): each successful weekly, monthly and yearly entry of
 * the returned JSON carries an income_share sentence or null, the days entry carries no
 * such key, a guest gets none, and the session copy the summary and drafts read stays
 * untouched (Decision 10).
 *
 * The fixture keeps every option off the single-payment path, which an option takes only
 * when one saving fits before the date (#643): three years out, three yearly savings fit.
 */
function pickDateFrequencies(?User $user, int $priceWhole = 6000): TestResponse
{
    $test = $user ? actingAs($user) : test();

    return $test
        ->withSession([
            'pick_date_step1' => [
                'price' => Money::of($priceWhole, 'EUR'),
                'starting_amount' => Money::of(0, 'EUR'),
            ],
        ])
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->post('/en/create-piggy-bank/pick-date/calculate-frequencies', [
            'purchase_date' => Carbon::now()->addYears(3)->toDateString(),
        ]);
}

beforeEach(function () {
    app()->setLocale('en');
});

it('adds the weekly share to the weekly option and null to the periods with no income', function () {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'weeks', 'amount' => 1000]);

    $json = pickDateFrequencies($user)->assertOk()->json();

    // The expected figure is derived from the amount the service actually quoted, so the
    // assertion pins the division rather than a hand-computed constant.
    $weeklyAmount = (float) $json['weeks']['amount']['amount']['amount'];
    $expected = (int) round($weeklyAmount / 1000 * 100);

    expect($json['weeks']['income_share'])->toBe(['label' => 'Share of your weekly income', 'value' => "{$expected}%"])
        ->and($json['months'])->toHaveKey('income_share')
        ->and($json['months']['income_share'])->toBeNull()
        ->and($json['years']['income_share'])->toBeNull()
        ->and($json['days'])->not->toHaveKey('income_share');
});

it('shows nothing for a currency that does not match the piggy bank', function () {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'USD', 'period' => 'weeks', 'amount' => 1000]);

    $json = pickDateFrequencies($user)->assertOk()->json();

    expect($json['weeks']['income_share'])->toBeNull();
});

it('adds no income_share key for a guest', function () {
    $json = pickDateFrequencies(null)->assertOk()->json();

    foreach (['days', 'weeks', 'months', 'years'] as $period) {
        expect($json[$period])->not->toHaveKey('income_share');
    }
});

it('keeps the session copy of the calculations free of any income share', function () {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'weeks', 'amount' => 1000]);

    $response = pickDateFrequencies($user)->assertOk();

    expect($response->json('weeks.income_share'))->not->toBeNull();

    $stored = session('pick_date_step3.calculations');

    expect($stored)->toHaveKeys(['days', 'weeks', 'months', 'years']);

    foreach ($stored as $entry) {
        expect($entry)->not->toHaveKey('income_share');
    }
});

it('renders the share in the pick-date card template', function () {
    $source = file_get_contents(base_path('resources/js/pick-date-strategy-frequency-options.js'));

    expect($source)->toContain('option.income_share.label');
    expect($source)->toContain('option.income_share.value');
    expect($source)->not->toContain('text-md');
});

// ──────────────────────────────────────────────────
// The missing-income box above the cards
// ──────────────────────────────────────────────────

it('names the rendered periods that have no income row, with a link to the profile page', function () {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'weeks', 'amount' => 1000]);

    $warning = pickDateFrequencies($user)->assertOk()->json('income_share_missing');

    expect($warning)->toContain('enter your monthly and yearly income in EUR')
        ->and($warning)->not->toContain('weekly')
        ->and($warning)->toContain('href="'.localizedRoute('localized.profile.edit').'"')
        ->and($warning)->toContain('>profile page</a>');
});

it('names all three periods when the user has no income at all', function () {
    $user = User::factory()->create();

    expect(pickDateFrequencies($user)->assertOk()->json('income_share_missing'))
        ->toContain('enter your weekly, monthly and yearly income in EUR');
});

it('leaves out a period whose option is a single payment', function () {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'weeks', 'amount' => 1000]);

    // Eleven months out only one yearly saving, tomorrow, fits before the date: a single
    // payment that never renders a card, while the weekly and monthly options still do.
    $json = actingAs($user)
        ->withSession([
            'pick_date_step1' => [
                'price' => Money::of(6000, 'EUR'),
                'starting_amount' => Money::of(0, 'EUR'),
            ],
        ])
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->post('/en/create-piggy-bank/pick-date/calculate-frequencies', [
            'purchase_date' => Carbon::now()->addMonths(11)->toDateString(),
        ])
        ->assertOk()
        ->json();

    expect($json['years']['frequency'])->toBe(1)
        ->and($json['income_share_missing'])->toContain('enter your monthly income in EUR')
        ->and($json['income_share_missing'])->not->toContain('yearly');
});

it('sends no box when every rendered period has a matching row, and none to a guest', function () {
    $user = User::factory()->create();

    foreach (['weeks' => 1000, 'months' => 4000, 'years' => 40000] as $period => $amount) {
        UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => $period, 'amount' => $amount]);
    }

    expect(pickDateFrequencies($user)->assertOk()->json())->not->toHaveKey('income_share_missing')
        ->and(pickDateFrequencies(null)->assertOk()->json())->not->toHaveKey('income_share_missing');
});

it('renders the box and skips its key when iterating the periods', function () {
    $source = file_get_contents(base_path('resources/js/pick-date-strategy-frequency-options.js'));

    expect($source)->toContain('data.income_share_missing');
    expect($source)->toContain("type === 'income_share_missing'");

    // The hint container sits below the button row, not above the cards.
    $blade = file_get_contents(base_path('resources/views/create-piggy-bank/pick-date/step-3.blade.php'));
    expect(strpos($blade, 'id="incomeShareMissing"'))->toBeGreaterThan(strpos($blade, 'id="nextButton"'));
});

// ──────────────────────────────────────────────────
// Enter-saving-amount: the card, the hint, and the draft (Decision 10)
// ──────────────────────────────────────────────────

it('renders the share row and the hint on the enter-saving-amount screen from the sibling keys only', function () {
    $source = file_get_contents(base_path('resources/js/enter-saving-amount-strategy.js'));

    expect($source)->toContain('displayFrequencyOptions(data.options, data.income_shares)')
        ->and($source)->toContain('incomeShare.label')
        ->and($source)->toContain('incomeShare.value')
        ->and($source)->toContain('data.income_share_missing')
        ->and($source)->toContain('currentTargetDatesData = options;')
        ->and($source)->not->toContain('text-md');

    $blade = file_get_contents(base_path('resources/views/create-piggy-bank/enter-saving-amount/step-3.blade.php'));
    expect(strpos($blade, 'id="incomeShareMissing"'))->toBeGreaterThan(strpos($blade, 'id="nextButton"'));
});

it('stores a draft whose step3_data carries no income share', function () {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'months', 'amount' => 4000]);

    $step1 = [
        'currency' => 'EUR',
        'name' => 'Trip',
        'price' => Money::of(600, 'EUR'),
        'starting_amount' => Money::of(0, 'EUR'),
        'preview' => [],
    ];

    // The options exactly as the browser would forward them into the hidden field.
    $options = actingAs($user)
        ->withSession(['pick_date_step1' => $step1])
        ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', ['saving_amount_whole' => 100])
        ->assertOk()
        ->json('options');

    actingAs($user)
        ->withSession([
            'chosen_strategy' => 'enter-saving-amount',
            'pick_date_step1' => $step1,
            'enter_saving_amount_step3' => [
                'selected_frequency' => 'months',
                'saving_amount' => Money::of(100, 'EUR'),
                'target_dates' => $options,
            ],
            'payment_schedule' => [['date' => '2027-01-01', 'amount' => 100]],
        ])
        ->post('/en/draft-piggy-banks/store')
        ->assertRedirect('/en/draft-piggy-banks');

    $draft = PiggyBankDraft::where('user_id', $user->id)->firstOrFail();

    expect(json_encode($draft->step3_data))->not->toContain('income_share')
        ->and($draft->step3_data['target_dates']['months'])->toHaveKeys(['periods', 'target_date_raw', 'target_date']);
});

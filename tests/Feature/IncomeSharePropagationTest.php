<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Models\UserIncome;

use function Pest\Laravel\actingAs;

/**
 * The income share on the scheduled detail page and the index card (#76), and the one test
 * Decision 10 exists for: change the income row and every surface shows the new figure on
 * its next render, with no piggy bank re-saved.
 *
 * Every factory column the surfaces read is pinned, because PiggyBankFactory randomises
 * frequency, currency, status and the goal columns, and ScheduledSavingFactory randomises
 * saving_number, amount and date. Helper names are prefixed: Pest loads every test file
 * into one global scope.
 */
beforeEach(function () {
    $this->withoutVite();
    app()->setLocale('en');
});

function incomeSharePiggyBank(User $owner, array $overrides = []): PiggyBank
{
    return PiggyBank::factory()->create(array_merge([
        'user_id' => $owner->id,
        'type' => 'scheduled',
        'status' => 'active',
        'currency' => 'EUR',
        'chosen_strategy' => 'pick-date',
        'selected_frequency' => 'months',
        'price' => 6000,
        'starting_amount' => 0,
        'final_total' => 6000,
        'uptodate_final_total' => null,
    ], $overrides));
}

function incomeShareRow(PiggyBank $piggyBank, float $amount, int $savingNumber = 1): ScheduledSaving
{
    return ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => $savingNumber,
        'amount' => $amount,
        'status' => 'pending',
        'saving_date' => now()->addMonths($savingNumber)->toDateString(),
        'archived' => false,
    ]);
}

function incomeShareUser(float $monthlyEur = 4000): User
{
    $user = User::factory()->create();

    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'months', 'amount' => $monthlyEur]);

    return $user;
}

// ──────────────────────────────────────────────────
// The scheduled detail page
// ──────────────────────────────────────────────────

it('shows the share on the detail page for an active and a paused piggy bank', function (string $status) {
    $user = incomeShareUser();
    $piggyBank = incomeSharePiggyBank($user, ['status' => $status]);
    incomeShareRow($piggyBank, 250); // 250 a month against 4,000 a month

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSeeInOrder(['Share of your monthly income', '6%'])
        ->assertDontSee('enter your monthly income');
})->with(['active', 'paused']);

it('shows neither the share nor the hint for a done or cancelled piggy bank', function (string $status) {
    $user = incomeShareUser();
    $piggyBank = incomeSharePiggyBank($user, ['status' => $status]);
    incomeShareRow($piggyBank, 250);

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertDontSee('Share of your')
        ->assertDontSee('as a share of your income');
})->with(['done', 'cancelled']);

it('shows nothing for a daily schedule', function () {
    $user = incomeShareUser();
    $piggyBank = incomeSharePiggyBank($user, ['selected_frequency' => 'days']);
    incomeShareRow($piggyBank, 10);

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertDontSee('Share of your')
        ->assertDontSee('as a share of your income');
});

it('shows nothing when the piggy bank has no schedule row', function () {
    $user = incomeShareUser();
    $piggyBank = incomeSharePiggyBank($user);

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertDontSee('Share of your')
        ->assertDontSee('as a share of your income');
});

it('shows the hint naming the period and the currency when no income row matches', function () {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'USD', 'period' => 'months', 'amount' => 4000]);
    $piggyBank = incomeSharePiggyBank($user);
    incomeShareRow($piggyBank, 250);

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('enter your monthly income in EUR on your', false)
        ->assertSee('>profile page</a>', false)
        ->assertDontSee('Share of your monthly income');
});

it('reads the current amount from the newest schedule row after a recalculation', function () {
    $user = incomeShareUser();
    $piggyBank = incomeSharePiggyBank($user);
    incomeShareRow($piggyBank, 250, 1);
    incomeShareRow($piggyBank, 500, 2)->update(['recalculation_version' => 2]); // the newest generation: 500 a month is 13%

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSeeInOrder(['Share of your monthly income', '13%']);
});

it('reads the chosen amount, not a smaller last saving, on the detail page and the card', function () {
    $user = incomeShareUser();
    $piggyBank = incomeSharePiggyBank($user, ['price' => 1300, 'final_total' => 1300]);

    // 200 a month for six months, then 100: 200 against 4,000 is 5%, 100 would be 3%
    foreach (range(1, 6) as $number) {
        incomeShareRow($piggyBank, 200, $number);
    }
    incomeShareRow($piggyBank, 100, 7);

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSeeInOrder(['Share of your monthly income', '5%'])
        ->assertDontSee('3%');

    actingAs($user)->get('/en/piggy-banks')
        ->assertOk()
        ->assertSeeInOrder(['Share of your monthly income', '5%']);
});

it('reads the first saving of the newest generation after a recalculation with a smaller last saving', function () {
    $user = incomeShareUser();
    $piggyBank = incomeSharePiggyBank($user);
    incomeShareRow($piggyBank, 250, 1);
    incomeShareRow($piggyBank, 250, 2)->update(['archived' => true]);
    incomeShareRow($piggyBank, 400, 3)->update(['recalculation_version' => 2]); // 400 is 10%
    incomeShareRow($piggyBank, 150, 4)->update(['recalculation_version' => 2]);

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSeeInOrder(['Share of your monthly income', '10%']);
});

it('survives the AJAX refresh of the financial summary for a scheduled piggy bank', function () {
    $user = incomeShareUser();
    $piggyBank = incomeSharePiggyBank($user);
    incomeShareRow($piggyBank, 250);

    $response = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}/financial-summary")->assertOk();

    // Only the first top-level element of this response survives the swap in
    // scheduled-savings.js, so the container must be that element. A substring, never the
    // whole tag, because a dev-mode tool injects data-source attributes into opening tags.
    $content = trim($response->getContent());
    $openingTag = substr($content, 0, strpos($content, '>'));

    expect($content)->toStartWith('<div')
        ->and($openingTag)->toContain('id="financial-summary-container"')
        ->and($content)->toContain('Share of your monthly income')
        ->and($content)->toContain('6%');
});

// ──────────────────────────────────────────────────
// The piggy bank card on the index page
// ──────────────────────────────────────────────────

it('shows the share on the card for an active and a paused piggy bank', function (string $status) {
    $user = incomeShareUser();
    $piggyBank = incomeSharePiggyBank($user, ['status' => $status]);
    incomeShareRow($piggyBank, 250);

    actingAs($user)->get('/en/piggy-banks')
        ->assertOk()
        ->assertSeeInOrder(['Share of your monthly income', '6%']);
})->with(['active', 'paused']);

it('shows no share and no hint on the card when no income row matches', function () {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'USD', 'period' => 'months', 'amount' => 4000]);
    $piggyBank = incomeSharePiggyBank($user);
    incomeShareRow($piggyBank, 250);

    actingAs($user)->get('/en/piggy-banks')
        ->assertOk()
        ->assertDontSee('Share of your')
        ->assertDontSee('enter your monthly income');
});

it('shows nothing on the card for a daily, done, cancelled or classic piggy bank', function (array $overrides) {
    $user = incomeShareUser();
    $piggyBank = isset($overrides['classic'])
        ? PiggyBank::factory()->classic()->create(['user_id' => $user->id, 'currency' => 'EUR'])
        : incomeSharePiggyBank($user, $overrides);

    if (! $piggyBank->isClassic()) {
        incomeShareRow($piggyBank, 250);
    }

    actingAs($user)->get('/en/piggy-banks')
        ->assertOk()
        ->assertDontSee('Share of your');
})->with([
    'daily' => [['selected_frequency' => 'days']],
    'done' => [['status' => 'done']],
    'cancelled' => [['status' => 'cancelled']],
    'classic' => [['classic' => true]],
]);

// ──────────────────────────────────────────────────
// Propagation: the test Decision 10 exists for
// ──────────────────────────────────────────────────

it('shows the new percentage on the detail page and the card as soon as the income changes', function () {
    $user = incomeShareUser(4000);
    $piggyBank = incomeSharePiggyBank($user);
    incomeShareRow($piggyBank, 250);

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->assertSeeInOrder(['Share of your monthly income', '6%']);
    actingAs($user)->get('/en/piggy-banks')->assertOk()->assertSeeInOrder(['Share of your monthly income', '6%']);

    $updatedAt = $piggyBank->fresh()->updated_at;

    // One UPDATE on the income row, nothing on the piggy bank. The relation is cached on
    // the authenticated instance, which survives across requests in a feature test.
    UserIncome::where('user_id', $user->id)->update(['amount' => 2000]);
    $user->unsetRelation('incomes');

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->assertSeeInOrder(['Share of your monthly income', '13%']);
    actingAs($user)->get('/en/piggy-banks')->assertOk()->assertSeeInOrder(['Share of your monthly income', '13%']);

    expect($piggyBank->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
});

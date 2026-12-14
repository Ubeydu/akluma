<?php

use App\Http\Controllers\PiggyBankCreateController;
use App\Models\PiggyBank;
use App\Models\User;
use Brick\Money\Money;
use Carbon\Carbon;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * The session a guest has after tapping "Log in to create" on the pick-date summary.
 *
 * @return array<string, mixed>
 */
function guestLeftPickDateSummary(): array
{
    return [
        PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY => 'pick-date',
        'chosen_strategy' => 'pick-date',
        'pick_date_step1' => ['name' => 'Bike'],
        'pick_date_step3' => ['selected_frequency' => 'weeks'],
    ];
}

// ──────────────────────────────────────────────────
// Guest stash from a scheduled summary (#565)
// ──────────────────────────────────────────────────

it('remembers the summary and sends a guest to register', function (string $strategy) {
    app()->setLocale('en');

    $this->withSession(['chosen_strategy' => $strategy])
        ->post('/en/create-piggy-bank/scheduled/stash', ['redirect_to' => 'register'])
        ->assertRedirect(localizedRoute('localized.register'));

    expect(session(PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY))->toBe($strategy);
})->with(['pick-date', 'enter-saving-amount']);

it('remembers the summary and sends a guest to log in', function () {
    app()->setLocale('en');

    $this->withSession(['chosen_strategy' => 'pick-date'])
        ->post('/en/create-piggy-bank/scheduled/stash', ['redirect_to' => 'login'])
        ->assertRedirect(localizedRoute('localized.login'));

    expect(session(PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY))->toBe('pick-date');
});

it('sends a guest to step 1 when no scheduled plan is in progress', function () {
    app()->setLocale('en');

    $this->post('/en/create-piggy-bank/scheduled/stash', ['redirect_to' => 'register'])
        ->assertRedirect(localizedRoute('localized.create-piggy-bank.step-1'))
        ->assertSessionHas('error');

    expect(session(PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY))->toBeNull();
});

it('rejects an unknown redirect target', function () {
    app()->setLocale('en');

    $this->withSession(['chosen_strategy' => 'pick-date'])
        ->post('/en/create-piggy-bank/scheduled/stash', ['redirect_to' => 'dashboard'])
        ->assertSessionHasErrors(['redirect_to']);

    expect(session(PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY))->toBeNull();
});

it('drops a classic stash when a guest leaves a scheduled summary', function () {
    app()->setLocale('en');

    $this->withSession([
        'chosen_strategy' => 'pick-date',
        'pending_classic_piggy_bank' => ['name' => 'Old Classic', 'currency' => 'EUR', 'link' => null, 'details' => null],
    ])->post('/en/create-piggy-bank/scheduled/stash', ['redirect_to' => 'register']);

    expect(session('pending_classic_piggy_bank'))->toBeNull();
});

it('drops the scheduled summary marker when a guest stashes a classic piggy bank', function () {
    app()->setLocale('en');

    $this->withSession([PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY => 'pick-date'])
        ->post('/en/create-piggy-bank/classic/stash', [
            'name' => 'Guest Bank',
            'currency' => 'USD',
            'redirect_to' => 'register',
        ]);

    expect(session(PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY))->toBeNull();
});

// ──────────────────────────────────────────────────
// Where the marker sends a user after sign-in (#565)
// ──────────────────────────────────────────────────

it('sends the user back to the pick-date summary in their language', function () {
    session([
        PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY => 'pick-date',
        'chosen_strategy' => 'pick-date',
        'pick_date_step1' => ['name' => 'Bike'],
        'pick_date_step3' => ['selected_frequency' => 'weeks'],
    ]);

    $redirect = PiggyBankCreateController::pendingScheduledSummaryRedirect('fr');

    expect($redirect->getTargetUrl())->toBe(localizedRoute('localized.create-piggy-bank.pick-date.show-summary', [], 'fr'))
        ->and(session()->has(PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY))->toBeFalse();
});

it('sends the user back to the enter-amount summary', function () {
    session([
        PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY => 'enter-saving-amount',
        'chosen_strategy' => 'enter-saving-amount',
        'pick_date_step1' => ['name' => 'Bike'],
        'enter_saving_amount_step3' => ['selected_frequency' => 'months'],
    ]);

    $redirect = PiggyBankCreateController::pendingScheduledSummaryRedirect('en');

    expect($redirect->getTargetUrl())->toBe(localizedRoute('localized.create-piggy-bank.enter-saving-amount.show-summary', [], 'en'));
});

it('falls through when the session no longer holds the plan', function (array $sessionData) {
    session($sessionData);

    expect(PiggyBankCreateController::pendingScheduledSummaryRedirect('en'))->toBeNull()
        ->and(session()->has(PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY))->toBeFalse();
})->with([
    'no marker' => [['chosen_strategy' => 'pick-date', 'pick_date_step1' => ['name' => 'Bike'], 'pick_date_step3' => []]],
    'strategy changed' => [[PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY => 'pick-date', 'chosen_strategy' => 'enter-saving-amount', 'pick_date_step1' => ['name' => 'Bike'], 'pick_date_step3' => []]],
    'creation cancelled' => [[PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY => 'pick-date']],
    'no pick-date step 3' => [[PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY => 'pick-date', 'chosen_strategy' => 'pick-date', 'pick_date_step1' => ['name' => 'Bike']]],
    'enter-amount card not chosen' => [[PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY => 'enter-saving-amount', 'chosen_strategy' => 'enter-saving-amount', 'pick_date_step1' => ['name' => 'Bike'], 'enter_saving_amount_step3' => []]],
]);

// ──────────────────────────────────────────────────
// Each way of signing in honours the marker (#565)
// ──────────────────────────────────────────────────

it('takes a guest back to the summary after a password login, in their language', function () {
    $user = User::factory()->create(['language' => 'tr']);

    $this->withSession(guestLeftPickDateSummary())
        ->post('/en/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(localizedRoute('localized.create-piggy-bank.pick-date.show-summary', [], 'tr'));

    $this->assertAuthenticatedAs($user);
});

it('prefers the summary over an intended url left by an earlier page', function () {
    $user = User::factory()->create(['language' => 'en']);

    $this->withSession([...guestLeftPickDateSummary(), 'url.intended' => '/en/vaults'])
        ->post('/en/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(localizedRoute('localized.create-piggy-bank.pick-date.show-summary', [], 'en'));
});

it('takes a guest back to the summary after registering with a password', function () {
    app()->setLocale('en');

    $this->withSession(guestLeftPickDateSummary())
        ->post('/en/register', [
            'name' => 'Test User',
            'email' => 'scheduled-guest@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'terms' => true,
            'privacy' => true,
        ])
        ->assertRedirect(localizedRoute('localized.create-piggy-bank.pick-date.show-summary', [], 'en'));

    $this->assertAuthenticated();
});

it('takes a guest back to the summary after a google sign-in', function () {
    $googleUser = new SocialiteUser;
    $googleUser->id = '565000001';
    $googleUser->name = 'Plan Saver';
    $googleUser->email = 'plan-saver@example.com';
    $googleUser->map(['id' => '565000001', 'name' => 'Plan Saver', 'email' => 'plan-saver@example.com']);

    $provider = $this->mock(Provider::class);
    $provider->shouldReceive('user')->andReturn($googleUser);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $this->withSession([...guestLeftPickDateSummary(), 'google_language' => 'fr'])
        ->get(route('auth.google.callback'))
        ->assertRedirect(localizedRoute('localized.create-piggy-bank.pick-date.show-summary', [], 'fr'));
});

it('lands on the usual page after login when the plan is gone', function () {
    $user = User::factory()->create(['language' => 'en']);

    $this->withSession([PiggyBankCreateController::PENDING_SCHEDULED_SUMMARY_SESSION_KEY => 'pick-date'])
        ->post('/en/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(localizedRoute('localized.piggy-banks.index', [], 'en'));
});

// ──────────────────────────────────────────────────
// The whole journey through the real endpoints (#565)
// ──────────────────────────────────────────────────

/**
 * A guest's plan for €1,200, built through the endpoints the wizard calls, with the clock
 * frozen on Thursday 8 October 2026 at noon UTC. Returns the summary URL.
 */
function guestBuildsScheduledPlan(string $strategy): string
{
    Carbon::setTestNow(Carbon::parse('2026-10-08 12:00:00', 'UTC'));

    test()->withSession([
        'chosen_strategy' => $strategy,
        'pick_date_step1' => [
            'name' => 'Guest plan',
            'currency' => 'EUR',
            'price' => Money::of(1200, 'EUR'),
            'starting_amount' => null,
            'link' => null,
            'details' => null,
            'preview' => [],
        ],
    ]);

    if ($strategy === 'pick-date') {
        test()->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => '2027-03-20'])
            ->assertOk();
        test()->postJson('/create-piggy-bank/pick-date/store-frequency', ['frequency_type' => 'months'])->assertOk();

        return '/en/create-piggy-bank/pick-date/show-summary';
    }

    $json = test()->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', ['saving_amount_whole' => 100])
        ->assertOk()
        ->json();
    test()->post('/en/create-piggy-bank/enter-saving-amount/process-step-3', [
        'selected_frequency' => 'months',
        'saving_amount' => '100.00',
        'target_dates' => json_encode($json['options']),
        'weekday' => '',
        'day_of_month' => '',
    ])->assertSessionHasNoErrors();

    return '/en/create-piggy-bank/enter-saving-amount/show-summary';
}

it('lets a guest sign up from the summary, come back to it and create the piggy bank', function (string $strategy, string $storeUrl) {
    app()->setLocale('en');
    $summaryUrl = guestBuildsScheduledPlan($strategy);

    $this->get($summaryUrl)->assertOk()
        ->assertSee('Log in to create')
        ->assertSee('Sign up to create')
        ->assertSee(__('guest_draft_save_description'))
        ->assertSeeInOrder([
            "Your plan is ready. To save it, sign up for free or log in. You won't need to fill anything in again.",
            'Sign up to create',
            'Not ready to sign up yet?',
            'Save this plan for later.',
            "Leave your email and we'll keep this plan for you. Later, sign up or log in with the same email, on any device, and you'll find it in My Drafts.",
        ])
        ->assertSeeInOrder([
            'Sign up to create',
            "After you sign up or log in on this device, we'll bring you back here. Then tap <strong class=\"font-semibold\">Create Piggy Bank</strong>.",
            'Not ready to sign up yet?',
        ], false)
        ->assertSee('x-data="{ showDraft: false }"', false)
        ->assertDontSee('action="'.url($storeUrl).'"', false);

    $this->post('/en/create-piggy-bank/scheduled/stash', ['redirect_to' => 'register'])
        ->assertRedirect(localizedRoute('localized.register'));

    $this->post('/en/register', [
        'name' => 'Plan Guest',
        'email' => 'plan-guest@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => true,
        'privacy' => true,
    ])->assertRedirect($summaryUrl);

    $this->get($summaryUrl)->assertOk()
        ->assertSee('action="'.url($storeUrl).'"', false)
        ->assertDontSee('Sign up to create')
        ->assertDontSee(__('guest_draft_save_description'))
        ->assertDontSee('Your plan is ready.')
        ->assertDontSee('we&#039;ll bring you back here', false)
        ->assertDontSee("we'll bring you back here", false)
        ->assertDontSee('Not ready to sign up yet?')
        ->assertDontSee('Save this plan for later.');

    $this->post($storeUrl)->assertRedirect();

    $user = User::where('email', 'plan-guest@example.com')->sole();
    $piggyBank = PiggyBank::where('user_id', $user->id)->sole();

    expect($piggyBank->name)->toBe('Guest plan')
        ->and($piggyBank->scheduledSavings()->count())->toBeGreaterThan(0);

})->with([
    'pick-date' => ['pick-date', '/en/create-piggy-bank/pick-date/store'],
    'enter-saving-amount' => ['enter-saving-amount', '/en/create-piggy-bank/enter-saving-amount/store'],
]);

it('opens the folded email draft when the guest comes back with an email error', function (string $strategy) {
    app()->setLocale('en');
    $summaryUrl = guestBuildsScheduledPlan($strategy);

    $this->from($summaryUrl)
        ->post('/en/draft-piggy-banks/guest-store', ['email' => ''])
        ->assertRedirect($summaryUrl)
        ->assertSessionHasErrors('email');

    $this->get($summaryUrl)->assertOk()
        ->assertSee('x-data="{ showDraft: true }"', false);
})->with(['pick-date', 'enter-saving-amount']);

<?php

use App\Models\PiggyBank;
use App\Models\User;
use App\Services\SavingDayService;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/*
 * Creating a classic piggy bank with the optional date to aim for (#1104), signed in and
 * through the guest stash. The date is independent of the target, must be after the saver's
 * today and at most ten years ahead. The frozen instant is 30 June in Los Angeles and already
 * 1 July in Auckland, so the same date is refused for one saver and accepted for another.
 */
beforeEach(function () {
    app()->setLocale('en');
    // 2027-06-30 22:00 UTC: 30 June 15:00 in Los Angeles, 1 July 10:00 in Auckland
    Carbon::setTestNow(Carbon::parse('2027-06-30 22:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('creates a classic piggy bank with any combination of target and date', function (?string $target, ?string $date) {
    $user = User::factory()->create(['timezone' => 'Pacific/Auckland']);

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Trip to Rome',
            'currency' => 'EUR',
            'classic_target' => $target,
            'classic_target_date' => $date,
            'timezone' => 'Pacific/Auckland',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $piggyBank = PiggyBank::where('user_id', $user->id)->sole();

    expect($piggyBank->type)->toBe('classic')
        ->and($piggyBank->classic_target === null ? null : (float) $piggyBank->classic_target)->toBe($target === null ? null : (float) $target)
        ->and($piggyBank->classic_target_date?->toDateString())->toBe($date)
        ->and($piggyBank->hasTarget())->toBe($target !== null)
        ->and($piggyBank->hasTargetDate())->toBe($date !== null);
})->with([
    'a date and no target' => [null, '2027-10-01'],
    'a target and no date' => ['500', null],
    'both' => ['500', '2027-10-01'],
    'neither' => [null, null],
]);

it('refuses a date that is not after the saver\'s today or is too far ahead', function (string $timezone, string $date, string $messageKey) {
    $user = User::factory()->create(['timezone' => $timezone]);

    actingAs($user)
        ->from('/en/create-piggy-bank/classic')
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Trip to Rome',
            'currency' => 'EUR',
            'classic_target_date' => $date,
        ])
        ->assertRedirect('/en/create-piggy-bank/classic')
        ->assertSessionHasErrors(['classic_target_date' => __($messageKey)]);

    expect(PiggyBank::where('user_id', $user->id)->exists())->toBeFalse();
})->with([
    'today in Auckland' => ['Pacific/Auckland', '2027-07-01', 'classic_target_date_after_today'],
    'yesterday in Auckland' => ['Pacific/Auckland', '2027-06-30', 'classic_target_date_after_today'],
    'today in Los Angeles' => ['America/Los_Angeles', '2027-06-30', 'classic_target_date_after_today'],
    'ten years and a day in Auckland' => ['Pacific/Auckland', '2037-07-02', 'classic_target_date_too_far'],
]);

it('accepts for a saver in Los Angeles the date that is today in Auckland', function () {
    $user = User::factory()->create(['timezone' => 'America/Los_Angeles']);

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Trip to Rome',
            'currency' => 'EUR',
            'classic_target_date' => '2027-07-01',
        ])
        ->assertSessionHasNoErrors();

    expect(PiggyBank::where('user_id', $user->id)->sole()->classic_target_date->toDateString())->toBe('2027-07-01');
});

it('judges a signed-in saver by the saved timezone, not the browser one', function () {
    $user = User::factory()->create(['timezone' => 'Pacific/Auckland']);

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Trip to Rome',
            'currency' => 'EUR',
            'classic_target_date' => '2027-07-01',
            'timezone' => 'America/Los_Angeles',
        ])
        ->assertSessionHasErrors(['classic_target_date']);
});

it('shows the target and date block on the form, with the earliest day for a signed-in saver only', function () {
    $user = User::factory()->create(['timezone' => 'Pacific/Auckland']);

    $html = actingAs($user)
        ->get('/en/create-piggy-bank/classic')
        ->assertOk()
        ->assertSeeInOrder([
            '3. Target and date (optional fields)',
            'Fill in one, both or neither.',
            'Target amount',
            'The amount you want to reach. Your piggy bank then shows a progress bar and how much is left.',
            'Date to aim for',
            'The day you want the money by, such as a trip or a birthday.',
            'Nothing happens by itself on that day.',
            'name="classic_target_date"',
            'min="2027-07-02"',
            'x-show="hasDate"',
            'Remove date',
            '4. Savings reminder (optional field)',
        ], false)
        ->assertDontSee('Leave it empty to save without a target.')
        ->assertDontSee('It is only shown on your piggy bank.')
        ->getContent();

    // Each info icon sits in a button, which gives it a tap area a finger can hit (#1116)
    expect(preg_match_all('/<button type="button" class="block p-3\.5 -m-3\.5 cursor-help"/', $html))->toBe(2)
        ->and(substr_count($html, 'role="tooltip"'))->toBe(2);

    auth()->logout();

    $this->get('/en/create-piggy-bank/classic')
        ->assertOk()
        ->assertSee('name="classic_target_date"', false)
        ->assertDontSee('min="2027', false)
        ->assertSee('id="stash_classic_target_date_login"', false)
        ->assertSee('id="stash_classic_target_date_register"', false);
});

it('carries the block wording in each locale', function (string $locale, array $expected) {
    app()->setLocale($locale);

    foreach ($expected as $key => $text) {
        expect(__($key))->toBe($text)
            ->and($text)->not->toContain('—')->not->toContain('–');
    }
})->with([
    'english' => ['en', [
        'classic_target_date_block_label' => '3. Target and date (optional fields)',
        'classic_target_date_block_hint' => 'Fill in one, both or neither.',
        'classic_target_date_label' => 'Date to aim for',
        'classic_target_date_remove' => 'Remove date',
        'classic_target_tooltip' => 'The amount you want to reach. Your piggy bank then shows a progress bar and how much is left. You can keep adding money after you reach it.',
        'classic_target_date_tooltip' => 'The day you want the money by, such as a trip or a birthday. Your piggy bank then shows the date and how many days are left. Nothing happens by itself on that day.',
    ]],
    'french' => ['fr', [
        'classic_target_date_block_label' => '3. Objectif et date (champs facultatifs)',
        'classic_target_date_block_hint' => "Remplissez l'un, les deux ou aucun.",
        'classic_target_date_label' => 'Date visée',
        'classic_target_date_remove' => 'Supprimer la date',
        'classic_target_tooltip' => "Le montant que vous voulez atteindre. Votre tirelire affiche alors une barre de progression et ce qu'il reste à épargner. Vous pouvez continuer à ajouter de l'argent une fois l'objectif atteint.",
        'classic_target_date_tooltip' => 'Le jour où vous voulez avoir la somme, par exemple pour un voyage ou un anniversaire. Votre tirelire affiche alors la date et le nombre de jours restants. Rien ne se passe tout seul ce jour-là.',
    ]],
    'turkish' => ['tr', [
        'classic_target_date_block_label' => '3. Hedef ve tarih (doldurulması zorunlu değil)',
        'classic_target_date_block_hint' => 'Birini ya da ikisini doldurabilir, ikisini de boş bırakabilirsin.',
        'classic_target_date_label' => 'Aklındaki tarih',
        'classic_target_date_remove' => 'Tarihi kaldır',
        'classic_target_tooltip' => 'Ulaşmak istediğin tutar. Kumbaranda bir ilerleme çubuğu ve kalan tutar gösterilir. Hedefe ulaştıktan sonra da para eklemeye devam edebilirsin.',
        'classic_target_date_tooltip' => 'Paranın hazır olmasını istediğin gün, örneğin bir tatil ya da doğum günü. Kumbaranda tarih ve kaç gün kaldığı gösterilir. O gün kendiliğinden bir şey olmaz.',
    ]],
]);

// ──────────────────────────────────────────────────
// The guest path
// ──────────────────────────────────────────────────

it('stashes a guest\'s date and judges it by the browser timezone', function () {
    $this->post('/en/create-piggy-bank/classic/stash', [
        'name' => 'Guest Trip',
        'currency' => 'EUR',
        'classic_target_date' => '2027-07-01',
        'timezone' => 'America/Los_Angeles',
        'redirect_to' => 'register',
    ])->assertSessionHasNoErrors();

    expect(session('pending_classic_piggy_bank.classic_target_date'))->toBe('2027-07-01')
        ->and(session(SavingDayService::BROWSER_TIMEZONE_SESSION_KEY))->toBe('America/Los_Angeles');
});

it('refuses in the guest stash the date that is already today in the browser timezone', function () {
    $this->post('/en/create-piggy-bank/classic/stash', [
        'name' => 'Guest Trip',
        'currency' => 'EUR',
        'classic_target_date' => '2027-07-01',
        'timezone' => 'Pacific/Auckland',
        'redirect_to' => 'register',
    ])->assertSessionHasErrors(['classic_target_date' => __('classic_target_date_after_today')]);

    expect(session('pending_classic_piggy_bank'))->toBeNull();
});

it('judges a guest without a browser timezone by UTC', function () {
    $this->post('/en/create-piggy-bank/classic/stash', [
        'name' => 'Guest Trip',
        'currency' => 'EUR',
        'classic_target_date' => '2027-06-30',
        'redirect_to' => 'login',
    ])->assertSessionHasErrors(['classic_target_date']);

    $this->post('/en/create-piggy-bank/classic/stash', [
        'name' => 'Guest Trip',
        'currency' => 'EUR',
        'classic_target_date' => '2027-07-01',
        'redirect_to' => 'login',
    ])->assertSessionHasNoErrors();
});

it('keeps a stashed date when the guest logs in', function () {
    $user = User::factory()->create(['timezone' => 'Pacific/Auckland']);

    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Stashed Trip',
        'currency' => 'EUR',
        'link' => null,
        'details' => null,
        'classic_target' => '500',
        'classic_target_date' => '2027-10-01',
    ]]);

    $this->post('/en/login', ['email' => $user->email, 'password' => 'password']);

    $piggyBank = PiggyBank::where('user_id', $user->id)->sole();

    expect($piggyBank->classic_target_date->toDateString())->toBe('2027-10-01')
        ->and((float) $piggyBank->classic_target)->toBe(500.0);
});

it('keeps a stashed date when the guest registers', function () {
    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Stashed Trip',
        'currency' => 'EUR',
        'link' => null,
        'details' => null,
        'classic_target_date' => '2027-10-01',
    ]]);

    $this->post('/en/register', [
        'name' => 'Test User',
        'email' => 'stashed-date@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => true,
        'privacy' => true,
    ]);

    $user = User::where('email', 'stashed-date@example.com')->sole();

    expect(PiggyBank::where('user_id', $user->id)->sole()->classic_target_date->toDateString())->toBe('2027-10-01');
});

it('creates the piggy bank without a date when the stashed one has passed by sign-in', function (string $stashedDate) {
    // 1 July in Auckland, so 30 June has passed and 1 July is today
    $user = User::factory()->create(['timezone' => 'Pacific/Auckland']);

    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Waited Trip',
        'currency' => 'EUR',
        'link' => null,
        'details' => null,
        'classic_target' => '500',
        'classic_target_date' => $stashedDate,
    ]]);

    $this->post('/en/login', ['email' => $user->email, 'password' => 'password']);

    $piggyBank = PiggyBank::where('user_id', $user->id)->sole();

    expect($piggyBank->classic_target_date)->toBeNull()
        ->and((float) $piggyBank->classic_target)->toBe(500.0);
})->with([
    'a date that has passed' => ['2027-06-30'],
    'a date that is today' => ['2027-07-01'],
]);

it('creates a piggy bank from a stash made before the date existed', function () {
    $user = User::factory()->create();

    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Old Stash',
        'currency' => 'EUR',
        'link' => null,
        'details' => null,
    ]]);

    $this->post('/en/login', ['email' => $user->email, 'password' => 'password']);

    expect(PiggyBank::where('user_id', $user->id)->sole()->classic_target_date)->toBeNull();
});

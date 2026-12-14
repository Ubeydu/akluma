<?php

use App\Models\User;
use App\Services\SavingDayService;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/**
 * The optional first saving date at step 1 of scheduled creation (#887): validated against
 * the saver's today in their own timezone (#962), guests included, and kept in the step 1
 * session key. The clock starts on Thursday 22 October 2026 at 22:00 UTC, which is
 * already 23 October in Istanbul.
 */
beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-10-22 22:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function firstSavingDateStep1(array $overrides = []): array
{
    return [
        'name' => 'Trip',
        'price_whole' => '1000',
        'price_cents' => '00',
        'currency' => 'EUR',
        ...$overrides,
    ];
}

it('stores a first saving date that is today or later', function () {
    actingAs(User::factory()->create(['timezone' => 'UTC']))
        ->post('/en/create-piggy-bank/step-2', firstSavingDateStep1(['start_date' => '2027-03-01']))
        ->assertOk()
        ->assertSessionHasNoErrors();

    expect(session('pick_date_step1.start_date'))->toBe('2027-03-01');
});

it('stores null when the first saving date is left empty', function () {
    actingAs(User::factory()->create())
        ->post('/en/create-piggy-bank/step-2', firstSavingDateStep1(['start_date' => '']))
        ->assertOk()
        ->assertSessionHasNoErrors();

    expect(session('pick_date_step1'))->toHaveKey('start_date')
        ->and(session('pick_date_step1.start_date'))->toBeNull();
});

it('stores the saver\'s today, which UTC has not reached yet', function () {
    // UTC is still on 22 October, Istanbul is on the 23rd.
    actingAs(User::factory()->create(['timezone' => 'Europe/Istanbul']))
        ->post('/en/create-piggy-bank/step-2', firstSavingDateStep1(['start_date' => '2026-10-23']))
        ->assertOk()
        ->assertSessionHasNoErrors();

    expect(session('pick_date_step1.start_date'))->toBe('2026-10-23');
});

it('refuses the saver\'s yesterday with its own message, even when it is UTC\'s today', function () {
    actingAs(User::factory()->create(['timezone' => 'Europe/Istanbul']))
        ->from('/en/create-piggy-bank/step-1')
        ->post('/en/create-piggy-bank/step-2', firstSavingDateStep1(['start_date' => '2026-10-22']))
        ->assertRedirect('/en/create-piggy-bank/step-1')
        ->assertSessionHasErrors(['start_date' => 'Your first saving date must be today or later.']);
});

it('refuses a date that is not a plain Y-m-d date', function () {
    actingAs(User::factory()->create())
        ->from('/en/create-piggy-bank/step-1')
        ->post('/en/create-piggy-bank/step-2', firstSavingDateStep1(['start_date' => '01/03/2027']))
        ->assertSessionHasErrors('start_date');
});

it('judges a guest against the browser timezone step 1 sent', function () {
    // UTC is on 22 October, so the 22nd would pass in UTC; Istanbul is already on the 23rd.
    $this->from('/en/create-piggy-bank/step-1')
        ->post('/en/create-piggy-bank/step-2', firstSavingDateStep1([
            'start_date' => '2026-10-22',
            'timezone' => 'Europe/Istanbul',
        ]))
        ->assertSessionHasErrors('start_date');

    $this->post('/en/create-piggy-bank/step-2', firstSavingDateStep1([
        'start_date' => '2026-10-23',
        'timezone' => 'Europe/Istanbul',
    ]))
        ->assertSessionHasNoErrors();
});

it('marks the first saving date as a date field with a calendar icon on touch screens', function () {
    $this->get('/en/create-piggy-bank/step-1')
        ->assertOk()
        ->assertSeeInOrder(['id="start_date"', 'data-date-input-icon'], false)
        ->assertSee('pointer-coarse:block', false);

    actingAs(User::factory()->create());

    $this->get('/en/create-piggy-bank/step-1')
        ->assertOk()
        ->assertSeeInOrder(['id="start_date"', 'data-date-input-icon'], false);
});

it('refills the first saving date on step 1 after Previous', function () {
    actingAs(User::factory()->create())
        ->post('/en/create-piggy-bank/step-2', firstSavingDateStep1(['start_choice' => 'other', 'start_date' => '2027-03-01']));

    $this->get('/en/create-piggy-bank/step-1')
        ->assertOk()
        ->assertSee('3. First saving date')
        ->assertDontSee('3. First saving date (optional field)')
        ->assertSee("startChoice: 'other'", false)
        ->assertSee('value="2027-03-01"', false)
        ->assertSee('4. Link if you are saving to buy something (optional field)')
        ->assertSee('6. I already saved some money (optional field)');
});

it('stores the date each choice stands for', function (array $input, ?string $expected) {
    // 22:00 UTC on 22 October is 01:00 on the 23rd in Istanbul.
    actingAs(User::factory()->create(['timezone' => 'Europe/Istanbul']))
        ->post('/en/create-piggy-bank/step-2', firstSavingDateStep1($input))
        ->assertOk()
        ->assertSessionHasNoErrors();

    expect(session('pick_date_step1.start_date'))->toBe($expected);
})->with([
    'tomorrow' => [['start_choice' => 'tomorrow'], null],
    'tomorrow ignores a leftover date' => [['start_choice' => 'tomorrow', 'start_date' => '2027-03-01'], null],
    'today is the saver\'s today' => [['start_choice' => 'today'], '2026-10-23'],
    'today ignores a leftover date' => [['start_choice' => 'today', 'start_date' => '2027-03-01'], '2026-10-23'],
    'another date' => [['start_choice' => 'other', 'start_date' => '2027-03-01'], '2027-03-01'],
    'another date that is today' => [['start_choice' => 'other', 'start_date' => '2026-10-23'], '2026-10-23'],
    'a page without the choice and a date' => [['start_date' => '2027-03-01'], '2027-03-01'],
    'a page without the choice or a date' => [[], null],
]);

it('judges Today in the signed-in saver\'s timezone on either side of their midnight', function (string $instant, string $expected) {
    Carbon::setTestNow(Carbon::parse($instant, 'UTC'));

    actingAs(User::factory()->create(['timezone' => 'Europe/Istanbul']))
        ->post('/en/create-piggy-bank/step-2', firstSavingDateStep1(['start_choice' => 'today', 'timezone' => 'Pacific/Kiritimati']))
        ->assertSessionHasNoErrors();

    expect(session('pick_date_step1.start_date'))->toBe($expected);
})->with([
    'a second before Istanbul\'s midnight' => ['2026-10-22 20:59:59', '2026-10-22'],
    'at Istanbul\'s midnight' => ['2026-10-22 21:00:00', '2026-10-23'],
]);

it('judges a guest\'s Today in the browser timezone, and in UTC without one', function () {
    // 22:00 UTC on 22 October: the 23rd in Istanbul, still the 22nd in UTC.
    $this->post('/en/create-piggy-bank/step-2', firstSavingDateStep1(['start_choice' => 'today', 'timezone' => 'Europe/Istanbul']))
        ->assertSessionHasNoErrors();

    expect(session('pick_date_step1.start_date'))->toBe('2026-10-23');

    session()->forget(SavingDayService::BROWSER_TIMEZONE_SESSION_KEY);

    $this->post('/en/create-piggy-bank/step-2', firstSavingDateStep1(['start_choice' => 'today']))
        ->assertSessionHasNoErrors();

    expect(session('pick_date_step1.start_date'))->toBe('2026-10-22');
});

it('asks for a date when Another date has none', function () {
    actingAs(User::factory()->create())
        ->from('/en/create-piggy-bank/step-1')
        ->post('/en/create-piggy-bank/step-2', firstSavingDateStep1(['start_choice' => 'other', 'start_date' => '']))
        ->assertRedirect('/en/create-piggy-bank/step-1')
        ->assertSessionHasErrors(['start_date' => 'Pick the date of your first saving.']);
});

it('refuses a choice that is not one of the three', function () {
    actingAs(User::factory()->create())
        ->from('/en/create-piggy-bank/step-1')
        ->post('/en/create-piggy-bank/step-2', firstSavingDateStep1(['start_choice' => 'yesterday']))
        ->assertSessionHasErrors('start_choice');
});

it('preselects the choice that matches the stored first saving date', function (?string $stored, string $choice, bool $showsDate) {
    // 10:00 UTC on 22 October: the saver's today is the 22nd.
    Carbon::setTestNow(Carbon::parse('2026-10-22 10:00:00', 'UTC'));

    $response = actingAs(User::factory()->create(['timezone' => 'UTC']))
        ->withSession(['pick_date_step1' => ['start_date' => $stored]])
        ->get('/en/create-piggy-bank/step-1')
        ->assertOk()
        ->assertSee("startChoice: '{$choice}'", false)
        ->assertSee('min="2026-10-22"', false);

    $showsDate
        ? $response->assertSee('value="'.$stored.'"', false)
        : $response->assertDontSee('value="'.($stored ?? '2026').'"', false);
})->with([
    'Tomorrow chosen earlier' => [null, 'tomorrow', false],
    'a passed date, which now means today' => ['2026-10-20', 'today', false],
    'the saver\'s today' => ['2026-10-22', 'today', false],
    'a later date' => ['2027-03-01', 'other', true],
]);

it('shows the no-reminder line only while Today is chosen', function () {
    $this->get('/en/create-piggy-bank/step-1')
        ->assertOk()
        ->assertSee("If your first saving is today, you won't get a reminder email for it.")
        ->assertSee("startChoice === 'today'", false);
});

it('opens a fresh step 1 on Today', function () {
    $this->get('/en/create-piggy-bank/step-1')
        ->assertOk()
        ->assertSee("startChoice: 'today'", false);

    actingAs(User::factory()->create());

    $this->get('/en/create-piggy-bank/step-1')
        ->assertOk()
        ->assertSee("startChoice: 'today'", false);
});

it('lists the choices as Today, Tomorrow, Another date', function () {
    $this->get('/en/create-piggy-bank/step-1')
        ->assertOk()
        ->assertSeeInOrder(['value="today"', 'value="tomorrow"', 'value="other"'], false);
});

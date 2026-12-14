<?php

use App\Models\PiggyBank;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/*
 * Setting a classic savings reminder at creation (#680), on all three paths: signed in, and
 * the guest stash carried through registration or login into PiggyBank::createClassic().
 */

beforeEach(function () {
    app()->setLocale('en');
    // Monday 12 October 2026, 10:00 in Europe/Paris
    Carbon::setTestNow(Carbon::parse('2026-10-12 08:00:00', 'UTC'));
});

function weeklyReminderFields(array $overrides = []): array
{
    return array_merge([
        'classic_reminder_enabled' => '1',
        'classic_reminder_amount' => '50.00',
        'classic_reminder_frequency' => 'weeks',
        'classic_reminder_weekday' => '5',
        'classic_reminder_day_of_month' => '',
    ], $overrides);
}

it('creates a classic piggy bank with a weekly reminder', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Holiday Fund',
            'currency' => 'EUR',
            ...weeklyReminderFields(),
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $piggyBank = PiggyBank::query()->where('user_id', $user->id)->sole();

    expect($piggyBank->classic_reminder_enabled)->toBeTrue()
        ->and($piggyBank->classic_reminder_amount)->toBe('50.00')
        ->and($piggyBank->classic_reminder_frequency)->toBe('weeks')
        ->and($piggyBank->reminder_weekday)->toBe(5)
        ->and($piggyBank->reminder_day_of_month)->toBeNull()
        ->and($piggyBank->classic_reminder_changed_at->equalTo(now()))->toBeTrue();
});

it('creates a classic piggy bank with a reminder on day 31', function () {
    $user = User::factory()->create();

    actingAs($user)->post('/en/create-piggy-bank/classic/store', [
        'name' => 'Rent Pot',
        'currency' => 'EUR',
        ...weeklyReminderFields([
            'classic_reminder_frequency' => 'months',
            'classic_reminder_day_of_month' => '31',
        ]),
    ])->assertSessionHasNoErrors();

    $piggyBank = PiggyBank::query()->where('user_id', $user->id)->sole();

    expect($piggyBank->reminder_day_of_month)->toBe(31)
        ->and($piggyBank->reminder_weekday)->toBeNull();
});

it('keeps the typed rule switched off when the switch is off', function () {
    $user = User::factory()->create();

    actingAs($user)->post('/en/create-piggy-bank/classic/store', [
        'name' => 'Holiday Fund',
        'currency' => 'EUR',
        ...weeklyReminderFields(['classic_reminder_enabled' => '0']),
    ])->assertSessionHasNoErrors();

    $piggyBank = PiggyBank::query()->where('user_id', $user->id)->sole();

    expect($piggyBank->classic_reminder_enabled)->toBeFalse()
        ->and($piggyBank->classic_reminder_amount)->toBe('50.00')
        ->and($piggyBank->classic_reminder_changed_at)->toBeNull();
});

it('creates a classic piggy bank with no reminder when the fields are not sent', function () {
    $user = User::factory()->create();

    actingAs($user)->post('/en/create-piggy-bank/classic/store', [
        'name' => 'Plain Jar',
        'currency' => 'USD',
    ])->assertSessionHasNoErrors();

    $piggyBank = PiggyBank::query()->where('user_id', $user->id)->sole();

    expect($piggyBank->classic_reminder_enabled)->toBeFalse()
        ->and($piggyBank->classic_reminder_amount)->toBeNull()
        ->and($piggyBank->classic_reminder_frequency)->toBeNull();
});

it('refuses an incomplete rule and brings the form back with the switch on', function () {
    $user = User::factory()->create();

    actingAs($user)
        ->from('/en/create-piggy-bank/classic')
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Holiday Fund',
            'currency' => 'EUR',
            ...weeklyReminderFields(['classic_reminder_weekday' => '']),
        ])
        ->assertRedirect('/en/create-piggy-bank/classic')
        ->assertSessionHasErrors(['classic_reminder_weekday' => __('classic_reminder_weekday_required')]);

    expect(PiggyBank::query()->where('user_id', $user->id)->exists())->toBeFalse();

    actingAs($user)->get('/en/create-piggy-bank/classic')
        ->assertOk()
        ->assertSee('reminderOn: true', false)
        ->assertSee("amount: '50.00'", false)
        ->assertSee(__('classic_reminder_weekday_required'));
});

it('shows the reminder switch off on a fresh form, with the first date for each day', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    // The first reminder for Friday is Friday 16 October, and a Monday rule waits a week.
    // @js() escapes the quotes of the embedded JSON as \u0022.
    actingAs($user)->get('/en/create-piggy-bank/classic')
        ->assertOk()
        ->assertSee(__('classic_reminder_label'))
        ->assertSee('role="switch"', false)
        ->assertSee('reminderOn: false', false)
        ->assertDontSee('Every week or every month')
        ->assertSee(__('classic_reminder_missing_day'))
        ->assertSee('x-bind:disabled="reminderBlocked || false"', false)
        ->assertSee(str_replace('"', '\\u0022', '"5":"Friday 16 October"'), false)
        ->assertSee(str_replace('"', '\\u0022', '"1":"Monday 19 October"'), false)
        ->assertSee(str_replace('"', '\\u0022', '"31":"Saturday 31 October"'), false);
});

it('carries a guest\'s rule through registration', function () {
    $this->post('/en/create-piggy-bank/classic/stash', [
        'name' => 'Guest Holiday',
        'currency' => 'EUR',
        'redirect_to' => 'register',
        ...weeklyReminderFields(),
    ])->assertRedirect();

    $this->post('/en/register', [
        'name' => 'Guest Saver',
        'email' => 'guest-saver@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => true,
        'privacy' => true,
    ])->assertSessionHas('success', __('classic_piggy_bank_created_with_reminder', ['date' => 'Friday 16 October']));

    $piggyBank = PiggyBank::query()->where('name', 'Guest Holiday')->sole();

    expect($piggyBank->classic_reminder_enabled)->toBeTrue()
        ->and($piggyBank->classic_reminder_amount)->toBe('50.00')
        ->and($piggyBank->reminder_weekday)->toBe(5)
        ->and($piggyBank->classic_reminder_changed_at)->not->toBeNull();
});

it('carries a guest\'s rule through login', function () {
    $user = User::factory()->create();

    $this->post('/en/create-piggy-bank/classic/stash', [
        'name' => 'Guest Rent',
        'currency' => 'EUR',
        'redirect_to' => 'login',
        ...weeklyReminderFields(['classic_reminder_frequency' => 'months', 'classic_reminder_day_of_month' => '1']),
    ])->assertRedirect();

    expect(PiggyBank::createClassicFromSession($user->id))->not->toBeNull();

    $piggyBank = PiggyBank::query()->where('name', 'Guest Rent')->sole();

    expect($piggyBank->classic_reminder_frequency)->toBe('months')
        ->and($piggyBank->reminder_day_of_month)->toBe(1);
});

it('refuses an incomplete rule in the guest stash', function () {
    $this->post('/en/create-piggy-bank/classic/stash', [
        'name' => 'Guest Holiday',
        'currency' => 'EUR',
        'redirect_to' => 'register',
        ...weeklyReminderFields(['classic_reminder_amount' => '']),
    ])->assertSessionHasErrors(['classic_reminder_amount']);

    expect(session('pending_classic_piggy_bank'))->toBeNull();
});

it('puts the target and the reminder above the folded link and details', function () {
    $user = User::factory()->create();

    $html = actingAs($user)->get('/en/create-piggy-bank/classic')->assertOk()->getContent();

    $currency = strpos($html, 'id="currency"');
    $target = strpos($html, 'id="classic_target"');
    $reminder = strpos($html, 'id="classic_reminder_amount"');
    $toggle = strpos($html, __('classic_more_details'));
    $link = strpos($html, 'id="link"');
    $details = strpos($html, 'id="details"');

    expect($currency < $target && $target < $reminder && $reminder < $toggle && $toggle < $link && $link < $details)->toBeTrue()
        ->and($html)->toContain('moreDetailsOpen: false')
        ->and($html)->toContain(__('classic_link_label'))
        ->and($html)->toContain(__('classic_details_label'));
});

it('opens the folded fields when one of them comes back with an error', function () {
    $user = User::factory()->create();

    actingAs($user)
        ->from('/en/create-piggy-bank/classic')
        ->post('/en/create-piggy-bank/classic/store', ['name' => 'Bike', 'currency' => 'EUR', 'link' => 'not a url'])
        ->assertSessionHasErrors(['link']);

    actingAs($user)->get('/en/create-piggy-bank/classic')->assertSee('moreDetailsOpen: true', false);
});

it('shows the time to reach the target on the create form only', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->withTarget(500)->create(['currency' => 'EUR']);

    actingAs($user)->get('/en/create-piggy-bank/classic')
        ->assertSee(str_replace('"', '\\u0022', json_encode(__('classic_reminder_projection_weeks_many'))), false)
        ->assertSee(__('classic_reminder_stops_at_target'));

    actingAs($user)->get("/en/piggy-banks/$piggyBank->id")
        ->assertSee('projectionTemplates: null', false)
        ->assertSee(__('classic_reminder_stops_at_target'));
});

it('confirms the first reminder date in the creation message', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', ['name' => 'Holiday Fund', 'currency' => 'EUR', ...weeklyReminderFields()])
        ->assertSessionHas('success', __('classic_piggy_bank_created_with_reminder', ['date' => 'Friday 16 October']));
});

it('keeps the plain creation message without a switched-on reminder', function (array $fields) {
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', ['name' => 'Plain Jar', 'currency' => 'EUR', ...$fields])
        ->assertSessionHas('success', __('classic_piggy_bank_created_success'));
})->with([
    'no reminder fields' => [[]],
    'switched off' => [['classic_reminder_enabled' => '0', 'classic_reminder_amount' => '50']],
]);

it('labels day 31 of the monthly reminder as the last day of the month (#826)', function (string $locale, string $option31) {
    app()->setLocale($locale);
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    actingAs($user)->get(localizedRoute('localized.create-piggy-bank.classic', [], $locale))
        ->assertOk()
        ->assertSee('<option value="30">30</option>', false)
        ->assertSee('<option value="31">'.e($option31).'</option>', false);
})->with([
    ['en', '31 (last day of the month)'],
    ['fr', '31 (dernier jour du mois)'],
    ['tr', '31 (ayın son günü)'],
]);

it('writes the creation messages without dashes', function (string $locale) {
    foreach (['classic_piggy_bank_created_success', 'classic_piggy_bank_created_with_reminder'] as $key) {
        expect(__($key, [], $locale))->not->toMatch('/[—–]/u');
    }
})->with(['en', 'fr', 'tr']);

<?php

use App\Models\User;
use App\Models\UserIncome;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->withoutVite();
    app()->setLocale('en');
});

/**
 * The profile income card (#76): one row per (currency, period), added and changed
 * through the same POST, removed through a DELETE keyed by the same pair, all scoped
 * through the signed-in user's relation. Wording is asserted against literal text.
 */

// ──────────────────────────────────────────────────
// Storing and changing
// ──────────────────────────────────────────────────

it('stores an income row with whole and cents joined', function () {
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/profile/income', [
            'currency' => 'EUR',
            'period' => 'months',
            'amount_whole' => '4000',
            'amount_cents' => '50',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/en/profile')
        ->assertSessionHas('success', 'Income saved.');

    $this->assertDatabaseHas('user_incomes', [
        'user_id' => $user->id,
        'currency' => 'EUR',
        'period' => 'months',
        'amount' => '4000.50',
    ]);
});

it('stores a zero-decimal currency without cents', function () {
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/profile/income', [
            'currency' => 'XOF',
            'period' => 'weeks',
            'amount_whole' => '25000',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/en/profile');

    $this->assertDatabaseHas('user_incomes', [
        'user_id' => $user->id,
        'currency' => 'XOF',
        'period' => 'weeks',
        'amount' => '25000.00',
    ]);
});

it('keeps one row when the same currency and period are posted twice', function () {
    $user = User::factory()->create();

    foreach (['1000', '1200'] as $whole) {
        actingAs($user)
            ->post('/en/profile/income', [
                'currency' => 'EUR',
                'period' => 'weeks',
                'amount_whole' => $whole,
                'amount_cents' => '00',
            ])
            ->assertSessionHasNoErrors();
    }

    expect(UserIncome::where('user_id', $user->id)->count())->toBe(1)
        ->and(UserIncome::where('user_id', $user->id)->value('amount'))->toBe('1200.00');
});

it('lets two periods for one currency coexist', function () {
    $user = User::factory()->create();

    foreach (['weeks' => '1000', 'years' => '40000'] as $period => $whole) {
        actingAs($user)
            ->post('/en/profile/income', [
                'currency' => 'EUR',
                'period' => $period,
                'amount_whole' => $whole,
                'amount_cents' => '00',
            ])
            ->assertSessionHasNoErrors();
    }

    expect(UserIncome::where('user_id', $user->id)->pluck('amount', 'period')->all())
        ->toBe(['weeks' => '1000.00', 'years' => '40000.00']);
});

// ──────────────────────────────────────────────────
// Removing
// ──────────────────────────────────────────────────

it('removes one row and leaves the other', function () {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'weeks', 'amount' => 1000]);
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'years', 'amount' => 40000]);

    actingAs($user)
        ->delete('/en/profile/income', ['currency' => 'EUR', 'period' => 'years'])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/en/profile')
        ->assertSessionHas('success', 'Income removed.');

    expect(UserIncome::where('user_id', $user->id)->pluck('period')->all())->toBe(['weeks']);
});

it('does not touch another user\'s row with the same currency and period', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $other->id, 'currency' => 'EUR', 'period' => 'months', 'amount' => 4000]);

    actingAs($owner)
        ->delete('/en/profile/income', ['currency' => 'EUR', 'period' => 'months'])
        ->assertRedirect('/en/profile');

    $this->assertDatabaseHas('user_incomes', ['user_id' => $other->id, 'currency' => 'EUR', 'period' => 'months']);
});

it('redirects cleanly when removing a pair that does not exist', function () {
    $user = User::factory()->create();

    actingAs($user)
        ->delete('/en/profile/income', ['currency' => 'USD', 'period' => 'months'])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/en/profile')
        ->assertSessionHas('success', 'Income removed.');
});

// ──────────────────────────────────────────────────
// Guests and validation
// ──────────────────────────────────────────────────

it('redirects a guest away from both income endpoints', function () {
    $this->post('/en/profile/income', ['currency' => 'EUR', 'period' => 'months', 'amount_whole' => '1', 'amount_cents' => '00'])
        ->assertRedirect('/en/login');

    $this->delete('/en/profile/income', ['currency' => 'EUR', 'period' => 'months'])
        ->assertRedirect('/en/login');

    expect(UserIncome::count())->toBe(0);
});

it('rejects an invalid store request', function (array $payload, string $field) {
    $user = User::factory()->create();

    actingAs($user)
        ->from('/en/profile')
        ->post('/en/profile/income', $payload)
        ->assertRedirect('/en/profile')
        ->assertSessionHasErrors($field);

    expect(UserIncome::count())->toBe(0);
})->with([
    'unknown currency' => [['currency' => 'XAU', 'period' => 'months', 'amount_whole' => '100', 'amount_cents' => '00'], 'currency'],
    'daily period' => [['currency' => 'EUR', 'period' => 'days', 'amount_whole' => '100', 'amount_cents' => '00'], 'period'],
    'zero amount' => [['currency' => 'EUR', 'period' => 'months', 'amount_whole' => '0', 'amount_cents' => '00'], 'amount_whole'],
    'missing cents on a decimal currency' => [['currency' => 'EUR', 'period' => 'months', 'amount_whole' => '100'], 'amount_cents'],
    'cents on XOF' => [['currency' => 'XOF', 'period' => 'months', 'amount_whole' => '100', 'amount_cents' => '50'], 'amount_cents'],
]);

it('rejects an invalid remove request', function (array $payload, string $field) {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'months', 'amount' => 4000]);

    actingAs($user)
        ->from('/en/profile')
        ->delete('/en/profile/income', $payload)
        ->assertRedirect('/en/profile')
        ->assertSessionHasErrors($field);

    expect(UserIncome::count())->toBe(1);
})->with([
    'unknown currency' => [['currency' => 'XAU', 'period' => 'months'], 'currency'],
    'daily period' => [['currency' => 'EUR', 'period' => 'days'], 'period'],
]);

// ──────────────────────────────────────────────────
// The profile page
// ──────────────────────────────────────────────────

it('renders every stored row in currency then period order, as the first card', function () {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'USD', 'period' => 'months', 'amount' => 3000]);
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'years', 'amount' => 40000]);
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'weeks', 'amount' => 1000.5]);

    $response = actingAs($user)->get('/en/profile')->assertOk();

    $response->assertSeeInOrder(['EUR, weekly', 'EUR, yearly', 'USD, monthly'])
        ->assertSeeInOrder(['Income', 'Notification Preferences'])
        ->assertSee('id="income-add-form"', false)
        ->assertSee('id="income-eur-weeks-cents"', false)
        ->assertSee('form="income-store-eur-weeks"', false)
        ->assertSee('form="income-destroy-eur-weeks"', false)
        ->assertSee('value="1000"', false)
        ->assertSee('value="50"', false);

    // The read-only line carries the amount with no symbol, because the label already names
    // the currency by code, and the edit controls are hidden until Edit.
    $response->assertSee('1,000.50')
        ->assertDontSee('€1,000.50')
        ->assertSee('40,000.00')
        ->assertSee('x-show="editing" x-cloak', false);
});

it('renders no cents box for a zero-decimal currency row', function () {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'XOF', 'period' => 'weeks', 'amount' => 25000]);

    actingAs($user)->get('/en/profile')
        ->assertOk()
        ->assertSee('id="income-xof-weeks-whole"', false)
        ->assertSee('value="25000"', false)
        ->assertSee('25,000')
        ->assertDontSee('25,000.00')
        ->assertDontSee('F CFA')
        ->assertDontSee('id="income-xof-weeks-cents"', false);
});

it('offers the add form with the three income periods and no daily option', function () {
    $user = User::factory()->create();

    $response = actingAs($user)->get('/en/profile')->assertOk();

    $response->assertSee('<option value="weeks"', false)
        ->assertSee('<option value="months"', false)
        ->assertSee('<option value="years"', false)
        ->assertDontSee('<option value="days"', false);
});

it('deletes the account of a user who entered an income', function () {
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'months', 'amount' => 4000]);

    actingAs($user)
        ->delete('/en/profile', ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/en');

    expect($user->fresh())->toBeNull()
        ->and(UserIncome::count())->toBe(0);
});

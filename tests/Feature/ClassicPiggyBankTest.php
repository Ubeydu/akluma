<?php

use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

// ──────────────────────────────────────────────────
// Choice Screen & Type Preference
// ──────────────────────────────────────────────────

it('shows the choice screen for authenticated users without a preference', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['preferred_piggy_bank_type' => null]);

    actingAs($user)
        ->get('/en/create-piggy-bank/choose-type')
        ->assertOk();
});

it('redirects to classic form when user has classic preference', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['preferred_piggy_bank_type' => 'classic']);

    actingAs($user)
        ->get('/en/create-piggy-bank/choose-type')
        ->assertRedirect('/en/create-piggy-bank/classic');
});

it('stores type selection and saves preference when remember is checked', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/choose-type', [
            'type' => 'classic',
            'remember_choice' => '1',
        ])
        ->assertRedirect();

    expect($user->fresh()->preferred_piggy_bank_type)->toBe('classic');
});

it('stores type selection without saving preference when remember is not checked', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/choose-type', [
            'type' => 'classic',
        ])
        ->assertRedirect();

    expect($user->fresh()->preferred_piggy_bank_type)->toBeNull();
});

it('clears the type preference', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['preferred_piggy_bank_type' => 'classic']);

    actingAs($user)
        ->get('/en/create-piggy-bank/clear-preference')
        ->assertRedirect();

    expect($user->fresh()->preferred_piggy_bank_type)->toBeNull();
});

// ──────────────────────────────────────────────────
// Classic Form & Creation
// ──────────────────────────────────────────────────

it('shows the classic piggy bank form for guests', function () {
    app()->setLocale('en');

    $this->get('/en/create-piggy-bank/classic')
        ->assertOk()
        ->assertSeeInOrder([
            'Fill in the details below. Then sign up for free or log in to save your piggy bank.',
            'Sign up to create',
            "After you sign up or log in on this device, your piggy bank is saved right away. You won't need to fill anything in again.",
        ]);
});

it('shows the classic form for authenticated users', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->get('/en/create-piggy-bank/classic')
        ->assertOk()
        ->assertDontSee('Fill in the details below. Then sign up for free or log in')
        ->assertDontSee('your piggy bank is saved right away');
});

it('creates a classic piggy bank with required fields only', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'My Savings Jar',
            'currency' => 'USD',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('piggy_banks', [
        'user_id' => $user->id,
        'type' => 'classic',
        'name' => 'My Savings Jar',
        'currency' => 'USD',
        'status' => 'active',
        'final_total' => 0,
    ]);
});

it('creates a classic piggy bank with all fields', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Vacation Fund',
            'currency' => 'EUR',
            'details' => 'Saving for summer trip',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('piggy_banks', [
        'user_id' => $user->id,
        'type' => 'classic',
        'name' => 'Vacation Fund',
        'currency' => 'EUR',
        'details' => 'Saving for summer trip',
    ]);
});

it('creates a classic piggy bank with a target', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Voyager',
            'currency' => 'USD',
            'classic_target' => '534.50',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $piggyBank = PiggyBank::where('user_id', $user->id)->firstOrFail();

    expect((float) $piggyBank->classic_target)->toBe(534.50)
        ->and($piggyBank->current_goal)->toBe(534.50)
        ->and($piggyBank->final_total)->toBe(0.0);
});

it('stores no target when the target field is left empty', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Rainy Day',
            'currency' => 'USD',
            'classic_target' => '',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(PiggyBank::where('user_id', $user->id)->firstOrFail()->classic_target)->toBeNull();
});

it('rejects an invalid classic target', function (string $currency, string $target, string $message) {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Test',
            'currency' => $currency,
            'classic_target' => $target,
        ])
        ->assertSessionHasErrors(['classic_target' => __($message)]);

    expect(PiggyBank::where('user_id', $user->id)->exists())->toBeFalse();
})->with([
    'decimals in a zero-decimal currency' => ['XOF', '5000.50', 'classic_target_invalid_whole'],
    'three decimals' => ['USD', '10.999', 'classic_target_invalid'],
    'not a number' => ['USD', 'abc', 'classic_target_invalid'],
    'zero' => ['USD', '0', 'classic_target_min'],
    'zero in a zero-decimal currency' => ['XOF', '0', 'classic_target_min'],
]);

it('accepts a whole target in a zero-decimal currency', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Moto',
            'currency' => 'XOF',
            'classic_target' => '250000',
        ])
        ->assertSessionHasNoErrors();

    expect((float) PiggyBank::where('user_id', $user->id)->firstOrFail()->classic_target)->toBe(250000.0);
});

it('preselects the profile currency on a first visit to the classic form', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['currency' => 'USD']);

    $html = actingAs($user)->get('/en/create-piggy-bank/classic')->assertOk()->getContent();

    expect(preg_match('/name="currency" value="USD"/', $html))->toBe(1)
        ->and(preg_match('/name="currency" value="XOF"/', $html))->toBe(0);
});

it('keeps the chosen currency when the classic form comes back with an error', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['currency' => 'USD']);

    actingAs($user)
        ->from('/en/create-piggy-bank/classic')
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Moto',
            'currency' => 'XOF',
            'classic_target' => '5000.5',
        ])
        ->assertRedirect('/en/create-piggy-bank/classic')
        ->assertSessionHasErrors(['classic_target']);

    $html = actingAs($user)->get('/en/create-piggy-bank/classic')->assertOk()->getContent();

    expect(preg_match('/name="currency" value="XOF"/', $html))->toBe(1)
        ->and(preg_match('/name="currency" value="USD"/', $html))->toBe(0)
        ->and($user->fresh()->currency)->toBe('USD');
});

it('shows the first classic form error in the flash popup as well as under the field', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->from('/en/create-piggy-bank/classic')
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Moto',
            'currency' => 'XOF',
            'classic_target' => '5000.5',
        ])
        ->assertRedirect('/en/create-piggy-bank/classic')
        ->assertSessionHas('error', __('classic_target_invalid_whole'))
        ->assertSessionHasErrors(['classic_target' => __('classic_target_invalid_whole')])
        ->assertSessionHasInput('name', 'Moto');
});

it('shows the first guest stash error in the flash popup as well as under the field', function () {
    app()->setLocale('en');

    $this->from('/en/create-piggy-bank/classic')
        ->post('/en/create-piggy-bank/classic/stash', [
            'name' => 'Guest Bank',
            'currency' => 'XOF',
            'classic_target' => '99.5',
            'redirect_to' => 'register',
        ])
        ->assertRedirect('/en/create-piggy-bank/classic')
        ->assertSessionHas('error', __('classic_target_invalid_whole'))
        ->assertSessionHasErrors(['classic_target'])
        ->assertSessionHasInput('name', 'Guest Bank');
});

it('shows no flash popup when the classic form is valid', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Fine',
            'currency' => 'USD',
        ])
        ->assertSessionMissing('error');
});

it('rejects classic piggy bank creation with invalid currency', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Test',
            'currency' => 'XYZ',
        ])
        ->assertSessionHasErrors(['currency']);
});

it('rejects classic piggy bank creation without a name', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => '',
            'currency' => 'USD',
        ])
        ->assertSessionHasErrors(['name']);
});

it('requires authentication to store a classic piggy bank', function () {
    app()->setLocale('en');

    $this->post('/en/create-piggy-bank/classic/store', [
        'name' => 'Test',
        'currency' => 'USD',
    ])->assertRedirect();

    $this->assertDatabaseMissing('piggy_banks', ['name' => 'Test']);
});

it('enforces the active piggy bank limit', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    PiggyBank::factory()
        ->count(PiggyBank::MAX_ACTIVE_PIGGY_BANKS)
        ->for($user)
        ->classic()
        ->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'One Too Many',
            'currency' => 'USD',
        ]);

    $this->assertDatabaseMissing('piggy_banks', ['name' => 'One Too Many']);
});

// ──────────────────────────────────────────────────
// Classic Show Page
// ──────────────────────────────────────────────────

it('shows the classic piggy bank detail page', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create();

    actingAs($user)
        ->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk();
});

it('returns 403 when viewing another users classic piggy bank', function () {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    actingAs($other)
        ->get("/en/piggy-banks/$piggyBank->id")
        ->assertForbidden();
});

// ──────────────────────────────────────────────────
// Add / Remove Money
// ──────────────────────────────────────────────────

it('adds money to a classic piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD']);

    $this->actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_add',
            'amount' => '50.00',
        ])
        ->assertSuccessful();

    $this->assertDatabaseHas('piggy_bank_transactions', [
        'piggy_bank_id' => $piggyBank->id,
        'type' => 'manual_add',
        'amount' => 50.00,
    ]);
});

it('withdraws money from a classic piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD']);

    $piggyBank->transactions()->create([
        'user_id' => $user->id,
        'type' => 'manual_add',
        'amount' => 100,
    ]);

    $this->actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_withdraw',
            'amount' => '30.00',
        ])
        ->assertSuccessful();

    $this->assertDatabaseHas('piggy_bank_transactions', [
        'piggy_bank_id' => $piggyBank->id,
        'type' => 'manual_withdraw',
        'amount' => -30.00,
    ]);
});

it('prevents withdrawing more than the balance', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD']);

    $piggyBank->transactions()->create([
        'user_id' => $user->id,
        'type' => 'manual_add',
        'amount' => 20,
    ]);

    $this->actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_withdraw',
            'amount' => '50.00',
        ])
        ->assertStatus(422);
});

it('saves an optional note with a money transaction', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD']);

    $this->actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_add',
            'amount' => '25.00',
            'note' => 'Birthday money',
        ])
        ->assertSuccessful();

    $this->assertDatabaseHas('piggy_bank_transactions', [
        'piggy_bank_id' => $piggyBank->id,
        'note' => 'Birthday money',
    ]);
});

it('rejects adding money with zero amount', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create();

    actingAs($user)
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_add',
            'amount' => '0',
        ])
        ->assertUnprocessable();
});

it('rejects adding money with invalid type', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create();

    actingAs($user)
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'steal',
            'amount' => '10.00',
        ])
        ->assertUnprocessable();
});

it('rejects decimal amounts for zero-decimal currencies', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create([
        'currency' => 'XOF',
    ]);

    actingAs($user)
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_add',
            'amount' => '10.50',
        ])
        ->assertUnprocessable();
});

it('prevents another user from adding money', function () {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    actingAs($other)
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_add',
            'amount' => '10.00',
        ])
        ->assertForbidden();
});

it('never changes the status of a classic piggy bank on a deposit', function (?float $target, string $amount) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $factory = PiggyBank::factory()->for($user)->classic();
    $piggyBank = ($target === null ? $factory : $factory->withTarget($target))->create(['currency' => 'USD']);

    actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_add',
            'amount' => $amount,
        ])
        ->assertSuccessful()
        ->assertJsonPath('piggy_bank_status', 'active');

    expect($piggyBank->fresh()->status)->toBe('active')
        ->and($piggyBank->fresh()->actual_completed_at)->toBeNull();
})->with([
    'no target' => [null, '50.00'],
    'deposit reaches the target' => [100.00, '100.00'],
    'deposit passes the target' => [100.00, '150.00'],
]);

it('flags the deposit that reaches a classic target, for the celebration', function (?float $target, float $before, string $type, string $amount, bool $reached, string $message) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $factory = PiggyBank::factory()->for($user)->classic();
    $piggyBank = ($target === null ? $factory : $factory->withTarget($target))->create(['currency' => 'USD']);

    if ($before > 0) {
        $piggyBank->transactions()->create(['user_id' => $user->id, 'type' => 'manual_add', 'amount' => $before]);
    }

    actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => $type,
            'amount' => $amount,
        ])
        ->assertSuccessful()
        ->assertJsonPath('goal_reached', $reached)
        ->assertJsonPath('message', __($message))
        ->assertJsonPath('piggy_bank_status', 'active');
})->with([
    'deposit lands exactly on the target' => [100.00, 60.00, 'manual_add', '40.00', true, 'You reached your goal!'],
    'deposit jumps past the target' => [100.00, 60.00, 'manual_add', '70.00', true, 'You saved more than your goal!'],
    'deposit stays below the target' => [100.00, 60.00, 'manual_add', '10.00', false, 'You successfully added money to your piggy bank'],
    'deposit when already past the target' => [100.00, 120.00, 'manual_add', '10.00', false, 'You successfully added money to your piggy bank'],
    'take-out never celebrates' => [100.00, 150.00, 'manual_withdraw', '10.00', false, 'You successfully took out some money from your piggy bank'],
    'no target never celebrates' => [null, 60.00, 'manual_add', '500.00', false, 'You successfully added money to your piggy bank'],
]);

it('refuses money moves on a done or cancelled classic piggy bank', function (string $status, string $type) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD']);
    $piggyBank->transactions()->create([
        'user_id' => $user->id,
        'type' => 'manual_add',
        'amount' => 50.00,
    ]);
    $piggyBank->update(['status' => $status]);

    actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => $type,
            'amount' => '10.00',
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', __('classic_money_locked_status'));

    expect($piggyBank->transactions()->count())->toBe(1)
        ->and($piggyBank->fresh()->status)->toBe($status);
})->with([
    'done, add' => ['done', 'manual_add'],
    'done, take out' => ['done', 'manual_withdraw'],
    'cancelled, add' => ['cancelled', 'manual_add'],
    'cancelled, take out' => ['cancelled', 'manual_withdraw'],
]);

it('redirects back with an error when a plain form posts money to a done classic piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD', 'status' => 'done']);

    actingAs($user)
        ->post("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_add',
            'amount' => '10.00',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors(['amount' => __('classic_money_locked_status')]);

    expect($piggyBank->transactions()->count())->toBe(0);
});

// ──────────────────────────────────────────────────
// Editing the Target
// ──────────────────────────────────────────────────

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function classicEditPayload(PiggyBank $piggyBank, array $overrides = []): array
{
    return array_merge([
        'name' => $piggyBank->name,
        'details' => $piggyBank->details,
        'vault_id' => null,
    ], $overrides);
}

it('sets, changes and clears the target of an active classic piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD']);

    foreach ([['300', 300.0], ['450.75', 450.75], ['', null]] as [$posted, $expected]) {
        actingAs($user)
            ->put("/en/piggy-banks/$piggyBank->id", classicEditPayload($piggyBank, ['classic_target' => $posted]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $stored = $piggyBank->fresh()->classic_target;
        expect($stored === null ? null : (float) $stored)->toBe($expected);
    }
});

it('accepts a target at or below what is already saved', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->withTarget(1000.00)->create(['currency' => 'USD']);
    $piggyBank->transactions()->create(['user_id' => $user->id, 'type' => 'manual_add', 'amount' => 600.00]);

    actingAs($user)
        ->put("/en/piggy-banks/$piggyBank->id", classicEditPayload($piggyBank, ['classic_target' => '500']))
        ->assertSessionHasNoErrors();

    expect($piggyBank->fresh()->hasReachedTarget())->toBeTrue()
        ->and($piggyBank->fresh()->status)->toBe('active');
});

it('refuses a target change on a done or cancelled classic piggy bank', function (string $status) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->withTarget(500.00)->create([
        'currency' => 'USD',
        'status' => $status,
    ]);

    actingAs($user)
        ->put("/en/piggy-banks/$piggyBank->id", classicEditPayload($piggyBank, ['classic_target' => '800']))
        ->assertSessionHasErrors(['classic_target' => __('classic_target_locked_status')]);

    actingAs($user)
        ->put("/en/piggy-banks/$piggyBank->id", classicEditPayload($piggyBank, ['classic_target' => '']))
        ->assertSessionHasErrors(['classic_target' => __('classic_target_locked_status')]);

    expect((float) $piggyBank->fresh()->classic_target)->toBe(500.0);
})->with(['done', 'cancelled']);

it('still saves a done classic piggy bank when its disabled target is not submitted', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->withTarget(500.00)->create([
        'currency' => 'USD',
        'status' => 'done',
    ]);

    actingAs($user)
        ->put("/en/piggy-banks/$piggyBank->id", classicEditPayload($piggyBank, ['name' => 'Renamed']))
        ->assertSessionHasNoErrors();

    expect($piggyBank->fresh()->name)->toBe('Renamed')
        ->and((float) $piggyBank->fresh()->classic_target)->toBe(500.0);
});

it('ignores a posted target on a scheduled piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create(['currency' => 'USD', 'status' => 'active', 'final_total' => 1000.00]);

    actingAs($user)
        ->put("/en/piggy-banks/$piggyBank->id", classicEditPayload($piggyBank, ['classic_target' => '50']))
        ->assertSessionHasNoErrors();

    expect($piggyBank->fresh()->classic_target)->toBeNull()
        ->and($piggyBank->fresh()->current_goal)->toBe(1000.00);
});

it('refuses a decimal target on an XOF classic piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'XOF']);

    actingAs($user)
        ->put("/en/piggy-banks/$piggyBank->id", classicEditPayload($piggyBank, ['classic_target' => '5000.5']))
        ->assertSessionHasErrors(['classic_target' => __('classic_target_invalid_whole')]);

    expect($piggyBank->fresh()->classic_target)->toBeNull();
});

it('shows an XOF target without decimals in the edit form so it can be saved back', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->withTarget(250000.00)->create(['currency' => 'XOF']);

    actingAs($user)
        ->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertSee('value="250000"', false)
        ->assertDontSee('value="250000.00"', false);
});

// ──────────────────────────────────────────────────
// Status Changes
// ──────────────────────────────────────────────────

it('marks a classic piggy bank as done', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create();

    actingAs($user)
        ->patchJson("/en/piggy-banks/$piggyBank->id/update-status-done", [
            'status' => 'done',
        ])
        ->assertSuccessful();

    expect($piggyBank->fresh()->status)->toBe('done');
    expect($piggyBank->fresh()->actual_completed_at)->not->toBeNull();
});

it('marks a classic piggy bank as cancelled', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create();

    actingAs($user)
        ->patchJson("/en/piggy-banks/$piggyBank->id/update-status-cancelled", [
            'status' => 'cancelled',
        ])
        ->assertSuccessful();

    expect($piggyBank->fresh()->status)->toBe('cancelled');
});

it('prevents changing status of an already done piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['status' => 'done']);

    actingAs($user)
        ->patchJson("/en/piggy-banks/$piggyBank->id/update-status-cancelled", [
            'status' => 'cancelled',
        ])
        ->assertStatus(400);
});

it('prevents changing status of an already cancelled piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['status' => 'cancelled']);

    actingAs($user)
        ->patchJson("/en/piggy-banks/$piggyBank->id/update-status-done", [
            'status' => 'done',
        ])
        ->assertStatus(400);
});

it('prevents another user from changing status', function () {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    actingAs($other)
        ->patchJson("/en/piggy-banks/$piggyBank->id/update-status-done", [
            'status' => 'done',
        ])
        ->assertForbidden();
});

it('prevents pausing a classic piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create();

    actingAs($user)
        ->patchJson("/en/piggy-banks/$piggyBank->id/pause")
        ->assertStatus(400);

    expect($piggyBank->fresh()->status)->toBe('active');
});

// ──────────────────────────────────────────────────
// Financial Summary Authorization
// ──────────────────────────────────────────────────

it('returns financial summary for the owner', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create();

    actingAs($user)
        ->get("/en/piggy-banks/$piggyBank->id/financial-summary")
        ->assertOk();
});

it('returns 403 for financial summary of another users piggy bank', function () {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    actingAs($other)
        ->get("/en/piggy-banks/$piggyBank->id/financial-summary")
        ->assertForbidden();
});

// ──────────────────────────────────────────────────
// Guest Stash Flow
// ──────────────────────────────────────────────────

it('stashes classic data in session and redirects to register', function () {
    app()->setLocale('en');

    $this->post('/en/create-piggy-bank/classic/stash', [
        'name' => 'Guest Bank',
        'currency' => 'USD',
        'link' => '',
        'details' => '',
        'redirect_to' => 'register',
    ])->assertRedirect();

    expect(session('pending_classic_piggy_bank'))->not->toBeNull();
    expect(session('pending_classic_piggy_bank.name'))->toBe('Guest Bank');
});

it('stashes the classic target for a guest', function () {
    app()->setLocale('en');

    $this->post('/en/create-piggy-bank/classic/stash', [
        'name' => 'Guest Bank',
        'currency' => 'USD',
        'classic_target' => '250',
        'redirect_to' => 'register',
    ])->assertRedirect();

    expect(session('pending_classic_piggy_bank.classic_target'))->toBe('250');
});

it('rejects an invalid classic target in the guest stash', function () {
    app()->setLocale('en');

    $this->post('/en/create-piggy-bank/classic/stash', [
        'name' => 'Guest Bank',
        'currency' => 'XOF',
        'classic_target' => '99.5',
        'redirect_to' => 'register',
    ])->assertSessionHasErrors(['classic_target']);

    expect(session('pending_classic_piggy_bank'))->toBeNull();
});

it('stashes classic data in session and redirects to login', function () {
    app()->setLocale('en');

    $this->post('/en/create-piggy-bank/classic/stash', [
        'name' => 'Guest Bank',
        'currency' => 'EUR',
        'link' => '',
        'details' => '',
        'redirect_to' => 'login',
    ])->assertRedirect();

    expect(session('pending_classic_piggy_bank.currency'))->toBe('EUR');
});

it('rejects stash with invalid currency', function () {
    app()->setLocale('en');

    $this->post('/en/create-piggy-bank/classic/stash', [
        'name' => 'Guest Bank',
        'currency' => 'XYZ',
        'redirect_to' => 'register',
    ])->assertSessionHasErrors(['currency']);
});

it('creates classic piggy bank after registration with stashed data', function () {
    app()->setLocale('en');

    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Stashed Bank',
        'currency' => 'USD',
        'link' => null,
        'details' => null,
        'classic_target' => '534',
    ]]);

    $this->post('/en/register', [
        'name' => 'Test User',
        'email' => 'stashtest@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => true,
        'privacy' => true,
    ]);

    $this->assertDatabaseHas('piggy_banks', [
        'type' => 'classic',
        'name' => 'Stashed Bank',
        'currency' => 'USD',
        'classic_target' => 534,
    ]);
});

it('creates classic piggy bank after login with stashed data', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Login Stashed Bank',
        'currency' => 'TRY',
        'link' => null,
        'details' => null,
    ]]);

    $this->post('/en/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertDatabaseHas('piggy_banks', [
        'user_id' => $user->id,
        'type' => 'classic',
        'name' => 'Login Stashed Bank',
        'currency' => 'TRY',
        // A session stashed before #594 has no target key, and still creates the bank
        'classic_target' => null,
    ]);
});

it('does not create piggy bank from session if user is at the limit', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    PiggyBank::factory()
        ->count(PiggyBank::MAX_ACTIVE_PIGGY_BANKS)
        ->for($user)
        ->classic()
        ->create();

    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Over Limit',
        'currency' => 'USD',
        'link' => null,
        'details' => null,
    ]]);

    $this->post('/en/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertDatabaseMissing('piggy_banks', ['name' => 'Over Limit']);
});

// ──────────────────────────────────────────────────
// Dashboard Stats Exclusion
// ──────────────────────────────────────────────────

it('loads dashboard with classic and scheduled piggy banks', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    PiggyBank::factory()->for($user)->classic()->create();
    PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'final_total' => 1000,
        'status' => 'active',
    ]);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertOk();
});

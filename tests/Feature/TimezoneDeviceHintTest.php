<?php

use App\Models\PiggyBank;
use App\Models\User;

// ──────────────────────────────────────────────────
// Where the hint renders on the piggy bank pages
// ──────────────────────────────────────────────────

test('the hint renders on an active scheduled piggy bank', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = PiggyBank::factory()->active()->for($user)->create();

    $this->actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('data-timezone-device-hint', false)
        ->assertSee('Change your time zone on the Profile page')
        ->assertSee('/en/profile#timezone', false);
});

test('the hint renders on an active classic piggy bank with its reminder on', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = PiggyBank::factory()->classic()->active()->withClassicReminder()->for($user)->create();

    $this->actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('data-timezone-device-hint', false);
});

test('the hint does not render on a classic piggy bank with its reminder off', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = PiggyBank::factory()->classic()->active()->for($user)->create(['classic_reminder_enabled' => false]);

    $this->actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertDontSee('data-timezone-device-hint', false);
});

test('the hint does not render on a piggy bank that is not active', function (string $status, bool $classic) {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $factory = PiggyBank::factory()->for($user);
    $factory = $classic ? $factory->classic()->withClassicReminder() : $factory;
    $piggyBank = $factory->create(['status' => $status]);

    $this->actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertDontSee('data-timezone-device-hint', false);
})->with([
    'paused scheduled' => ['paused', false],
    'done scheduled' => ['done', false],
    'cancelled scheduled' => ['cancelled', false],
    'paused classic' => ['paused', true],
    'done classic' => ['done', true],
    'cancelled classic' => ['cancelled', true],
]);

test('the hint names the saved zone and carries the hidden device zone', function () {
    $user = User::factory()->create(['timezone' => 'Asia/Kolkata', 'timezone_hint_hidden_for' => 'Europe/Istanbul']);
    $piggyBank = PiggyBank::factory()->active()->for($user)->create();

    $this->actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertSee('time zone, Kolkata (GMT+5:30)', false)
        ->assertSee('Istanbul', false);
});

// ──────────────────────────────────────────────────
// Hide and show
// ──────────────────────────────────────────────────

test('hiding stores the device zone under its canonical name', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->postJson(route('localized.timezone-hint.hide', ['locale' => 'en']), ['timezone' => 'Asia/Calcutta'])
        ->assertOk()
        ->assertJson(['status' => 'hidden']);

    expect($user->fresh())
        ->timezone_hint_hidden_for->toBe('Asia/Kolkata')
        ->timezone->toBe('Europe/Paris');
});

test('hiding refuses a zone that cannot be resolved', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->postJson(route('localized.timezone-hint.hide', ['locale' => 'en']), ['timezone' => 'Mars/Olympus_Mons'])
        ->assertUnprocessable();

    expect($user->fresh()->timezone_hint_hidden_for)->toBeNull();
});

test('showing again clears the hidden zone and returns to the time zone card', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris', 'timezone_hint_hidden_for' => 'Europe/Istanbul']);

    $this->actingAs($user)
        ->post(route('localized.timezone-hint.show', ['locale' => 'en']))
        ->assertRedirect('/en/profile#timezone');

    expect($user->fresh()->timezone_hint_hidden_for)->toBeNull();
});

test('a guest can neither hide nor show the hint', function () {
    $this->postJson(route('localized.timezone-hint.hide', ['locale' => 'en']), ['timezone' => 'Europe/Istanbul'])
        ->assertUnauthorized();

    $this->post(route('localized.timezone-hint.show', ['locale' => 'en']))
        ->assertRedirect();
});

test('hiding allows ten requests a minute and refuses the eleventh', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($user)->postJson(route('localized.timezone-hint.hide', ['locale' => 'en']), ['timezone' => 'Europe/Istanbul'])->assertOk();
    }

    $this->actingAs($user)
        ->postJson(route('localized.timezone-hint.hide', ['locale' => 'en']), ['timezone' => 'Europe/Istanbul'])
        ->assertTooManyRequests();
});

test('the profile card carries the hidden zone and the show again form', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris', 'timezone_hint_hidden_for' => 'Europe/Istanbul']);

    $this->actingAs($user)
        ->get('/en/profile')
        ->assertSee('Hidden on piggy bank pages.')
        ->assertSee('Show it again')
        ->assertSee('id="timezone-hint-show"', false);
});

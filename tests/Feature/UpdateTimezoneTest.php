<?php

use App\Models\User;

test('a signed-in user can change their time zone', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => 'Europe/Istanbul'])
        ->assertRedirect('/en/profile')
        ->assertSessionHas('status', 'timezone-updated');

    expect($user->fresh()->timezone)->toBe('Europe/Istanbul');
});

test('an alias reported by a browser is accepted and stored under its canonical name', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => 'Asia/Calcutta'])
        ->assertSessionHasNoErrors();

    expect($user->fresh()->timezone)->toBe('Asia/Kolkata');
});

test('an invalid time zone is refused and the stored one is kept', function (mixed $timezone) {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => $timezone])
        ->assertSessionHasErrors('timezone');

    expect($user->fresh()->timezone)->toBe('Europe/Paris');
})->with([
    'missing' => [null],
    'empty' => [''],
    'unknown' => ['Mars/Olympus_Mons'],
    'too long' => [str_repeat('a', 65)],
    'not a string' => [['Europe/Istanbul']],
]);

test('saving a time zone clears a hidden device hint', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris', 'timezone_hint_hidden_for' => 'Europe/Istanbul']);

    $this->actingAs($user)
        ->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => 'Africa/Abidjan']);

    expect($user->fresh()->timezone_hint_hidden_for)->toBeNull();
});

test('a refused time zone leaves a hidden device hint in place', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris', 'timezone_hint_hidden_for' => 'Europe/Istanbul']);

    $this->actingAs($user)
        ->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => 'Mars/Olympus_Mons']);

    expect($user->fresh()->timezone_hint_hidden_for)->toBe('Europe/Istanbul');
});

test('saving a time zone writes nothing to the session key the old endpoint used', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => 'Europe/Istanbul'])
        ->assertSessionMissing('user_timezone');
});

test('a guest cannot change a time zone', function () {
    $this->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => 'Europe/Istanbul'])
        ->assertRedirect();

    $this->assertGuest();
});

test('activity heartbeats do not use up the time zone limit', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris', 'timezone_hint_hidden_for' => 'Europe/Istanbul']);

    foreach (range(1, 30) as $beat) {
        $this->actingAs($user)->postJson('/activity/heartbeat', ['seconds' => 30, 'source' => 'web']);
    }

    $this->actingAs($user)
        ->post(route('localized.timezone-hint.show', ['locale' => 'en']))
        ->assertRedirect('/en/profile#timezone');

    $this->actingAs($user)
        ->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => 'Europe/Istanbul'])
        ->assertRedirect('/en/profile');
});

test('the endpoint allows ten changes a minute and refuses the eleventh', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($user)
            ->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => 'Europe/Istanbul'])
            ->assertRedirect();
    }

    $this->actingAs($user)
        ->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => 'Europe/Istanbul'])
        ->assertTooManyRequests();
});

<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;

test('login screen opens on the email code form', function () {
    $this->get('/en/login')
        ->assertOk()
        ->assertSee('Email me a code')
        ->assertDontSee('name="password"', false);
});

test('login screen shows the password form with ?password=1', function () {
    $this->get('/en/login?password=1')
        ->assertOk()
        ->assertSee('name="password"', false)
        ->assertDontSee('Email me a code');
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create(['language' => 'en']);

    $response = $this->post('/en/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect('/en/piggy-banks');
});

test('a turkish user logging in from the english login page lands on a turkish url and keeps their language', function () {
    $user = User::factory()->create(['language' => 'tr']);

    $response = $this->post('/en/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect('/tr/kumbaralarim');

    $this->get($response->headers->get('Location'))->assertOk();

    expect($user->fresh()->language)->toBe('tr');
});

test('a turkish user logging in from the english login page with a stashed piggy bank gets a turkish success message', function () {
    $user = User::factory()->create(['language' => 'tr']);

    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Login Stashed Bank',
        'currency' => 'TRY',
        'link' => null,
        'details' => null,
    ]]);

    $response = $this->post('/en/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect('/tr/kumbaralarim');
    $response->assertSessionHas('success', __('classic_piggy_bank_created_success', [], 'tr'));
});

test('a guest piggy bank with a savings reminder names the first reminder date in the user\'s language after login', function () {
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-10-12 08:00:00', 'UTC'));
    $user = User::factory()->create(['language' => 'tr', 'timezone' => 'Europe/Istanbul']);

    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Login Stashed Bank',
        'currency' => 'TRY',
        'link' => null,
        'details' => null,
        'classic_reminder_enabled' => '1', 'classic_reminder_amount' => '50.00', 'classic_reminder_frequency' => 'weeks', 'classic_reminder_weekday' => '5',
    ]]);

    $this->post('/en/login', ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHas('success', __('classic_piggy_bank_created_with_reminder', ['date' => '16 Ekim Cuma'], 'tr'));
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post('/en/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

it('sets remember me cookie when remember checkbox is checked', function () {
    $user = User::factory()->create();

    $response = $this->post('/en/login', [
        'email' => $user->email,
        'password' => 'password',
        'remember' => '1',
    ]);

    $this->assertAuthenticated();
    $response->assertCookie(Auth::guard()->getRecallerName());
});

it('does not set remember me cookie when remember checkbox is unchecked', function () {
    $user = User::factory()->create();

    $response = $this->post('/en/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertCookieMissing(Auth::guard()->getRecallerName());
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post('/en/logout');

    $this->assertGuest();
    $response->assertRedirect('/en');
});

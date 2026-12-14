<?php

use App\Http\Controllers\PlausibleProxyController;
use App\Mail\LoginCodeMail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

beforeEach(function () {
    app()->setLocale('en');
    config([
        'services.plausible.enabled' => true,
        'services.plausible.script_id' => 'pa-test123',
    ]);
});

function fakeGoogleUser(string $id, string $email): void
{
    $googleUser = new SocialiteUser;
    $googleUser->id = $id;
    $googleUser->name = 'Jane Doe';
    $googleUser->email = $email;
    $googleUser->map(['id' => $id, 'name' => 'Jane Doe', 'email' => $email]);

    $provider = test()->mock(Provider::class);
    $provider->shouldReceive('user')->andReturn($googleUser);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
}

/**
 * The page a signup lands on fires the event once; the next page does not.
 */
function assertSignupFiresOnce(string $landingUrl): void
{
    test()->get($landingUrl)
        ->assertOk()
        ->assertSee('src="/stats/js"', false)
        ->assertSee("plausible('Signup')", false);

    test()->get($landingUrl)
        ->assertOk()
        ->assertDontSee("plausible('Signup')", false)
        ->assertDontSee('src="/stats/js"', false);
}

// ──────────────────────────────────────────────────
// The three signup paths
// ──────────────────────────────────────────────────

it('fires Signup once after a password signup', function () {
    $response = $this->post('/en/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => true,
        'privacy' => true,
    ]);

    $response->assertSessionHas(PlausibleProxyController::SIGNUP_SESSION_KEY, true);

    assertSignupFiresOnce($response->headers->get('Location'));
});

it('fires Signup once after a Google signup', function () {
    fakeGoogleUser('123456789', 'jane@example.com');

    $response = $this->get(route('auth.google.callback'));

    $response->assertSessionHas(PlausibleProxyController::SIGNUP_SESSION_KEY, true);

    assertSignupFiresOnce($response->headers->get('Location'));
});

it('fires Signup once after an email-code signup', function () {
    Mail::fake();

    $this->post(localizedRoute('localized.email-code.store', [], 'en'), [
        'email' => 'newcomer@example.com',
        'terms' => '1',
        'privacy' => '1',
    ]);

    $response = $this->post(localizedRoute('localized.email-code.verify', [], 'en'), [
        'code' => Mail::sent(LoginCodeMail::class)->last()->code,
        'terms' => '1',
        'privacy' => '1',
        'timezone' => 'Europe/Paris',
    ]);

    $response->assertSessionHas(PlausibleProxyController::SIGNUP_SESSION_KEY, true);

    assertSignupFiresOnce($response->headers->get('Location'));
});

// ──────────────────────────────────────────────────
// Sign-ins that create nothing
// ──────────────────────────────────────────────────

it('does not mark a Google sign-in into an existing account', function () {
    User::factory()->create(['email' => 'jane@example.com', 'google_id' => '123456789']);
    fakeGoogleUser('123456789', 'jane@example.com');

    $this->get(route('auth.google.callback'))
        ->assertSessionMissing(PlausibleProxyController::SIGNUP_SESSION_KEY);
});

it('does not mark an email-code sign-in into an existing account', function () {
    Mail::fake();
    User::factory()->create(['email' => 'known@example.com']);

    $this->post(localizedRoute('localized.email-code.store', [], 'en'), [
        'email' => 'known@example.com',
        'terms' => '1',
        'privacy' => '1',
    ]);

    $this->post(localizedRoute('localized.email-code.verify', [], 'en'), [
        'code' => Mail::sent(LoginCodeMail::class)->last()->code,
        'terms' => '1',
        'privacy' => '1',
    ])->assertSessionMissing(PlausibleProxyController::SIGNUP_SESSION_KEY);
});

// ──────────────────────────────────────────────────
// Disabled
// ──────────────────────────────────────────────────

it('still clears the key when Plausible is off', function () {
    config(['services.plausible.enabled' => false]);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession([PlausibleProxyController::SIGNUP_SESSION_KEY => true])
        ->get('/en/dashboard')
        ->assertOk()
        ->assertDontSee("plausible('Signup')", false)
        ->assertSessionMissing(PlausibleProxyController::SIGNUP_SESSION_KEY);
});

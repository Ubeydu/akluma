<?php

use App\Helpers\RouteHelper;
use App\Models\User;
use App\Services\AccountSignInService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

function googleIdentity(string $id, string $email, ?string $name = 'Google Name'): SocialiteUser
{
    $googleUser = new SocialiteUser;
    $googleUser->map(['id' => $id, 'name' => $name, 'email' => $email]);

    return $googleUser;
}

function fakeGoogleCallbackUser(SocialiteUser $googleUser): void
{
    $provider = test()->mock(Provider::class);
    $provider->shouldReceive('user')->andReturn($googleUser);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
}

function insertSessionRow(string $id, ?int $userId): void
{
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $userId,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'payload' => base64_encode('a:0:{}'),
        'last_activity' => now()->timestamp,
    ]);
}

// ──────────────────────────────────────────────────
// New accounts
// ──────────────────────────────────────────────────

test('an email code creates a passwordless, verified account with consent and the code method', function () {
    Event::fake([Registered::class]);

    $result = app(AccountSignInService::class)->findOrCreateByEmail(' Ayse.Yilmaz@Example.com ', [
        'timezone' => 'Europe/Istanbul',
        'language' => 'tr',
    ]);

    $user = $result['user']->fresh();

    expect($result['created'])->toBeTrue()
        ->and($result['passwordCleared'])->toBeFalse()
        ->and($user->email)->toBe('ayse.yilmaz@example.com')
        ->and($user->name)->toBe('ayse.yilmaz')
        ->and($user->hasPassword())->toBeFalse()
        ->and($user->google_id)->toBeNull()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->accepted_terms_at)->not->toBeNull()
        ->and($user->accepted_privacy_at)->not->toBeNull()
        ->and($user->timezone)->toBe('Europe/Istanbul')
        ->and($user->language)->toBe('tr')
        ->and($user->registration_method)->toBe(User::REGISTRATION_EMAIL_CODE);

    Event::assertDispatched(Registered::class, fn (Registered $event) => $event->user->is($user));
});

test('a new account without a timezone or language falls back to UTC and en', function () {
    $user = app(AccountSignInService::class)->findOrCreateByEmail('blank@example.com', [
        'timezone' => '',
        'language' => null,
    ])['user']->fresh();

    expect($user->timezone)->toBe('UTC')
        ->and($user->language)->toBe('en');
});

test('a new google account records the google method and fires Registered', function () {
    Event::fake([Registered::class]);
    fakeGoogleCallbackUser(googleIdentity('592000001', 'newgoogle592@example.com', 'Jane Doe'));

    $this->get(route('auth.google.callback'));

    $user = User::where('email', 'newgoogle592@example.com')->sole();

    expect($user->registration_method)->toBe(User::REGISTRATION_GOOGLE)
        ->and($user->name)->toBe('Jane Doe');

    Event::assertDispatched(Registered::class, fn (Registered $event) => $event->user->is($user));
});

test('a password registration records the password method', function () {
    $this->post('/en/register', [
        'name' => 'Password User',
        'email' => 'password592@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => true,
        'privacy' => true,
    ]);

    expect(User::where('email', 'password592@example.com')->value('registration_method'))
        ->toBe(User::REGISTRATION_PASSWORD);
});

// ──────────────────────────────────────────────────
// Existing accounts
// ──────────────────────────────────────────────────

test('an email code signs in to an existing google account without changing it', function () {
    $existing = User::factory()->googleOAuth()->create([
        'email' => 'ayse@example.com',
        'registration_method' => User::REGISTRATION_GOOGLE,
    ]);

    $result = app(AccountSignInService::class)->findOrCreateByEmail('AYSE@example.com', ['language' => 'fr']);

    expect($result['created'])->toBeFalse()
        ->and($result['passwordCleared'])->toBeFalse()
        ->and($result['user']->is($existing))->toBeTrue()
        ->and($existing->fresh()->registration_method)->toBe(User::REGISTRATION_GOOGLE)
        ->and($existing->fresh()->language)->toBe($existing->language)
        ->and(User::count())->toBe(1);
});

test('an email code keeps the password of a verified password account', function () {
    $existing = User::factory()->create(['email' => 'verified@example.com']);
    $hash = $existing->getAttributes()['password'];

    $result = app(AccountSignInService::class)->findOrCreateByEmail('verified@example.com', []);

    expect($result['passwordCleared'])->toBeFalse()
        ->and($existing->fresh()->getAttributes()['password'])->toBe($hash);
});

test('an email code clears the password, remember token and sessions of an unverified password account', function () {
    config(['session.driver' => 'database']);

    $existing = User::factory()->unverified()->create(['email' => 'prehijack@example.com']);
    $other = User::factory()->create();
    $oldRememberToken = $existing->remember_token;

    insertSessionRow('attacker-session', $existing->id);
    insertSessionRow('other-user-session', $other->id);
    insertSessionRow('guest-session', null);

    $result = app(AccountSignInService::class)->findOrCreateByEmail('prehijack@example.com', []);

    $existing->refresh();

    expect($result['passwordCleared'])->toBeTrue()
        ->and($existing->hasPassword())->toBeFalse()
        ->and($existing->remember_token)->not->toBe($oldRememberToken)
        ->and($existing->email_verified_at)->not->toBeNull()
        ->and(DB::table('sessions')->pluck('id')->sort()->values()->all())->toBe(['guest-session', 'other-user-session']);
});

test('sessions are left alone when the session driver is not the database', function () {
    config(['session.driver' => 'array']);

    $existing = User::factory()->unverified()->create(['email' => 'arraydriver@example.com']);
    insertSessionRow('kept-session', $existing->id);

    $result = app(AccountSignInService::class)->findOrCreateByEmail('arraydriver@example.com', []);

    expect($result['passwordCleared'])->toBeTrue()
        ->and(DB::table('sessions')->where('id', 'kept-session')->exists())->toBeTrue();
});

test('an unverified account without a password is verified and nothing is cleared', function () {
    $existing = User::factory()->unverified()->create(['email' => 'nopassword@example.com', 'password' => null]);

    $result = app(AccountSignInService::class)->findOrCreateByEmail('nopassword@example.com', []);

    expect($result['passwordCleared'])->toBeFalse()
        ->and($existing->fresh()->email_verified_at)->not->toBeNull();
});

test('google clears the password of an unverified password account and shows the notice', function () {
    app()->setLocale('en');

    $existing = User::factory()->unverified()->create([
        'email' => 'googleprehijack@example.com',
        'google_id' => null,
        'language' => 'en',
    ]);

    fakeGoogleCallbackUser(googleIdentity('592000002', 'googleprehijack@example.com'));

    $response = $this->get(route('auth.google.callback'));

    $existing->refresh();

    expect($existing->hasPassword())->toBeFalse()
        ->and($existing->google_id)->toBe('592000002')
        ->and($existing->email_verified_at)->not->toBeNull();

    $response->assertSessionHas('info', 'This email address already had an Akluma account. It was created with a password, but the email was never confirmed. We could not be sure that password was yours, so we turned it off to keep your account safe. Nothing else changed. Next time, log in with Google or with a code sent to your email. If you want to use a password, choose "Forgot your password?" on the login page.');
    $this->assertAuthenticatedAs($existing);
});

test('the notice is in the user saved language', function () {
    app()->setLocale('en');

    User::factory()->unverified()->create([
        'email' => 'turkish592@example.com',
        'google_id' => null,
        'language' => 'tr',
    ]);

    fakeGoogleCallbackUser(googleIdentity('592000003', 'turkish592@example.com'));

    $this->get(route('auth.google.callback'))
        ->assertSessionHas('info', 'Bu e-posta adresiyle daha önce bir Akluma hesabı açılmış. Hesap bir şifreyle açılmış ama e-posta hiç onaylanmamış. O şifrenin sana ait olduğundan emin olamadık, bu yüzden hesabını korumak için şifreyi kapattık. Başka hiçbir şey değişmedi. Bir dahaki sefere Google ile ya da e-postana gelen kodla giriş yap. Şifre kullanmak istersen giriş sayfasında "Şifremi unuttum" bağlantısını seç.');
});

test('google keeps the password of a verified account and shows no notice', function () {
    $existing = User::factory()->create(['email' => 'googleverified@example.com', 'google_id' => null]);

    fakeGoogleCallbackUser(googleIdentity('592000004', 'googleverified@example.com'));

    $this->get(route('auth.google.callback'))->assertSessionMissing('info');

    expect($existing->fresh()->hasPassword())->toBeTrue();
});

test('google does not change the registration method of an existing account', function () {
    $existing = User::factory()->create([
        'email' => 'methodkept@example.com',
        'google_id' => null,
        'registration_method' => User::REGISTRATION_PASSWORD,
    ]);

    fakeGoogleCallbackUser(googleIdentity('592000005', 'methodkept@example.com'));

    $this->get(route('auth.google.callback'));

    expect($existing->fresh()->registration_method)->toBe(User::REGISTRATION_PASSWORD);
});

// ──────────────────────────────────────────────────
// Finishing the sign-in
// ──────────────────────────────────────────────────

test('google sign-in starts a fresh session', function () {
    User::factory()->googleOAuth()->create(['email' => 'freshsession@example.com', 'google_id' => '592000006']);
    fakeGoogleCallbackUser(googleIdentity('592000006', 'freshsession@example.com'));

    $sessionIdBefore = app('session.store')->getId();

    $this->get(route('auth.google.callback'));

    expect(app('session.store')->getId())->not->toBe($sessionIdBefore);
});

test('google sign-in remembers the user', function () {
    User::factory()->googleOAuth()->create(['email' => 'remember592@example.com', 'google_id' => '592000007']);
    fakeGoogleCallbackUser(googleIdentity('592000007', 'remember592@example.com'));

    $response = $this->get(route('auth.google.callback'));

    $rememberCookie = collect($response->headers->getCookies())
        ->first(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_web_'));

    expect($rememberCookie)->not->toBeNull();
});

test('google sign-in goes to the intended page when there is one', function () {
    app()->setLocale('en');

    User::factory()->googleOAuth()->create([
        'email' => 'intended592@example.com',
        'google_id' => '592000008',
        'language' => 'en',
    ]);
    fakeGoogleCallbackUser(googleIdentity('592000008', 'intended592@example.com'));

    $intended = RouteHelper::localizedRoute('localized.piggy-banks.index', [], 'en');

    $this->withSession(['url.intended' => $intended])
        ->get(route('auth.google.callback'))
        ->assertRedirect($intended);
});

test('the password-cleared notice is flashed to stay until closed', function () {
    User::factory()->unverified()->create(['email' => 'persist592@example.com', 'google_id' => null]);
    fakeGoogleCallbackUser(googleIdentity('592000009', 'persist592@example.com'));

    $this->get(route('auth.google.callback'))->assertSessionHas('flash_persistent', true);
});

test('a persistent flash renders without auto-close and an ordinary one keeps it', function () {
    $user = User::factory()->create(['language' => 'en']);

    $this->actingAs($user)
        ->withSession(['info' => 'Stays on screen', 'flash_persistent' => true])
        ->get('/en/dashboard')
        ->assertSee('Stays on screen')
        ->assertDontSee('x-init="autoClose()"', false);

    $this->actingAs($user)
        ->withSession(['info' => 'Closes itself'])
        ->get('/en/dashboard')
        ->assertSee('Closes itself')
        ->assertSee('x-init="autoClose()"', false);
});

test('the notice exists in every locale', function () {
    foreach (['en', 'tr', 'fr'] as $locale) {
        expect(json_decode(file_get_contents(base_path("lang/{$locale}.json")), true))->toHaveKey('password_cleared_notice');
    }
});

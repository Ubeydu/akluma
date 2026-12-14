<?php

use App\Mail\LoginCodeMail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

beforeEach(function () {
    app()->setLocale('en');
});

// ──────────────────────────────────────────────────
// What each page shows
// ──────────────────────────────────────────────────

test('login opens with the heading, google first, then the code form and the password link', function () {
    $html = $this->get('/en/login')->assertOk()->getContent();

    expect($html)->toContain('Log in')
        ->toContain('Continue with Google')
        ->toContain('Enter your email and we will send you a 6-digit code.')
        ->toContain('By continuing, you agree to our')
        ->toContain('Use a password instead')
        ->toContain('href="http://localhost/en/login?password=1"')
        ->toContain(e("Don't have an account?"))
        ->and(strpos($html, 'Continue with Google'))->toBeLessThan(strpos($html, 'Enter your email and we will send you'));
});

test('the password login has no google button and links back to the code form', function () {
    $this->get('/en/login?password=1')
        ->assertOk()
        ->assertSee('Log in with a password')
        ->assertSee('Forgot it?')
        ->assertSee('Remember me')
        ->assertSee('aria-label="Show password"', false)
        ->assertSee('Use an email code instead')
        ->assertDontSee('Continue with Google')
        ->assertDontSee('passwordrules=', false);
});

test('register reads as sign-up: heading, three steps and an optional name field', function () {
    $html = $this->get('/en/register')->assertOk()->getContent();

    expect($html)->toContain('Create your free account')
        ->toContain('Continue with Google')
        ->toContain('Enter your email.')
        ->toContain('Type the 6-digit code we send you.')
        ->toContain('Start saving. No password to remember.')
        ->toContain('Your name (optional)')
        ->toContain('id="code-name"')
        ->toContain('Already have an account?')
        ->and(strpos($html, 'id="code-name"'))->toBeLessThan(strpos($html, 'id="code-email"'));

    expect(preg_match('/<input[^>]*id="code-name"[^>]*>/', $html, $nameInput))->toBe(1)
        ->and($nameInput[0])->not->toContain('required');
});

test('the login page code form has no name field', function () {
    $this->get('/en/login')->assertOk()->assertDontSee('id="code-name"', false);
});

test('the password register form has no checkboxes, carries the hidden consent fields and the checklist', function () {
    $html = $this->get('/en/register?password=1')->assertOk()->getContent();

    expect($html)->toContain('Create your account with a password')
        ->toContain('<input type="hidden" name="terms" value="1">')
        ->toContain('<input type="hidden" name="privacy" value="1">')
        ->not->toContain('type="checkbox" name="terms"')
        ->not->toContain('register-policy-check')
        ->toContain('By continuing, you agree to our')
        ->toContain('At least 8 characters')
        ->toContain('Passwords match')
        ->toContain('passwordrules="minlength: 8;"')
        ->not->toContain('Continue with Google');
});

test('a code link from an error fills the code form with the email', function () {
    $this->get('/en/login?email=ayse%40example.com')
        ->assertOk()
        ->assertSee('value="ayse@example.com"', false);
});

// ──────────────────────────────────────────────────
// Consent on the password register form
// ──────────────────────────────────────────────────

test('registering with a password records both consent timestamps and the method', function () {
    $this->post('/en/register', [
        'name' => 'Consent User',
        'email' => 'consent@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => '1',
        'privacy' => '1',
    ]);

    $user = User::where('email', 'consent@example.com')->sole();

    expect($user->accepted_terms_at)->not->toBeNull()
        ->and($user->accepted_privacy_at)->not->toBeNull()
        ->and($user->registration_method)->toBe(User::REGISTRATION_PASSWORD);
});

// ──────────────────────────────────────────────────
// Dead ends point to the code
// ──────────────────────────────────────────────────

test('a failed password login stays on the password form and offers the email code', function () {
    User::factory()->googleOAuth()->create(['email' => 'googleonly@example.com', 'language' => 'en']);

    $response = $this->from('/en/login?password=1')->post('/en/login', [
        'email' => 'googleonly@example.com',
        'password' => 'whatever-password',
    ]);

    $response->assertRedirect('/en/login?password=1');

    $html = $this->get('/en/login?password=1')->getContent();

    expect($html)->toContain('These credentials do not match our records.')
        ->toContain(e("Don't remember your password, or never had one? We can email you a code instead."))
        ->toContain('form="email-code-offer"')
        ->toContain('<form id="email-code-offer" method="POST" action="http://localhost/en/email-code"')
        ->toContain('<input type="hidden" name="email" value="googleonly@example.com">')
        ->toContain('By continuing, you agree to our');

    $this->assertGuest();
});

test('the offer button sends the code and opens the code screen in one step', function () {
    Mail::fake();

    $this->post(localizedRoute('localized.email-code.store', [], 'en'), [
        'email' => 'googleonly@example.com',
        'terms' => '1',
        'privacy' => '1',
    ])->assertRedirect(localizedRoute('localized.email-code.show', [], 'en'));

    Mail::assertSent(LoginCodeMail::class, fn ($mail) => $mail->hasTo('googleonly@example.com'));
});

test('a refused code request from the offer is shown on the password form', function () {
    $this->withSession(['errors' => (new ViewErrorBag)->put('emailCode', new MessageBag(['email' => 'You can ask for a new code in a few minutes.']))])
        ->get('/en/login?password=1')
        ->assertSee('You can ask for a new code in a few minutes.');
});

test('registering with an email that has an account offers the email code', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->from('/en/register?password=1')->post('/en/register', [
        'name' => 'Someone',
        'email' => 'taken@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => '1',
        'privacy' => '1',
    ])->assertRedirect('/en/register?password=1');

    $html = $this->get('/en/register?password=1')->getContent();

    expect($html)->not->toContain('The email has already been taken.')
        ->toContain('There is already an Akluma account with this email. Maybe you created it before, or someone else used your email. Either way, a code sent to this email proves it is yours and logs you in.')
        ->toContain('form="email-code-offer"')
        ->toContain('<input type="hidden" name="email" value="taken@example.com">');
});

test('an invalid email on the register form does not offer the email code', function () {
    $this->from('/en/register?password=1')->post('/en/register', [
        'name' => 'Someone',
        'email' => 'nobody-yet@example.com',
        'password' => 'short',
        'password_confirmation' => 'short',
        'terms' => '1',
        'privacy' => '1',
    ]);

    $this->get('/en/register?password=1')
        ->assertDontSee('form="email-code-offer"', false);
});

test('every new page string exists in every locale', function (string $key) {
    foreach (['en', 'tr', 'fr'] as $locale) {
        expect(json_decode(file_get_contents(base_path("lang/{$locale}.json")), true))->toHaveKey($key);
    }
})->with([
    'auth_sign_in_title', 'auth_register_title', 'auth_password_sign_in_title', 'auth_password_register_title',
    'auth_continue_with_google', 'email_code_instruction', 'register_step_email', 'register_step_code', 'register_step_start', 'name_optional', 'auth_use_password',
    'auth_use_email_code', 'register_email_taken_offer', 'login_failed_code_offer', 'auth_forgot_short', 'auth_sign_in_button',
    'auth_create_account_button', 'auth_no_account_prompt', 'auth_create_account_link', 'auth_have_account_prompt',
    'auth_sign_in_link',
]);

test('on the password login, Tab goes from the email field straight to the password field', function () {
    $html = $this->get('/en/login?password=1')->getContent();

    expect(strpos($html, 'id="email"'))->toBeLessThan(strpos($html, 'id="password"'))
        ->and(strpos($html, 'id="password"'))->toBeLessThan(strpos($html, 'Forgot it?'));
});

test('the english pages say log in, the word the rest of the app uses', function () {
    expect($this->get('/en/login')->getContent())->not->toContain('Sign in<')
        ->and($this->get('/en/login?password=1')->getContent())->toContain('Log in with a password');
});

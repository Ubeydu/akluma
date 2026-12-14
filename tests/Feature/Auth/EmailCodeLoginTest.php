<?php

use App\Helpers\RouteHelper;
use App\Http\Controllers\Auth\EmailCodeController;
use App\Mail\LoginCodeMail;
use App\Models\LoginCode;
use App\Models\PiggyBankDraft;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    // The testing env defaults to tr, which would hide a redirect that ignores the locale.
    app()->setLocale('en');
    Mail::fake();
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Ask for a code from the English login page and return the code that was emailed.
 */
function requestEmailCode(string $email, string $locale = 'en'): string
{
    test()->post(localizedRoute('localized.email-code.store', [], $locale), [
        'email' => $email,
        'terms' => '1',
        'privacy' => '1',
    ]);

    return Mail::sent(LoginCodeMail::class)->last()->code;
}

/**
 * Submit the code screen the way its form does, hidden fields included.
 *
 * @param  array<string, string>  $overrides
 */
function submitEmailCode(string $code, array $overrides = []): TestResponse
{
    return test()->post(localizedRoute('localized.email-code.verify', [], 'en'), array_merge([
        'code' => $code,
        'terms' => '1',
        'privacy' => '1',
        'timezone' => 'Europe/Paris',
    ], $overrides));
}

function wrongCodeFor(string $code): string
{
    return $code === '000000' ? '111111' : '000000';
}

// ──────────────────────────────────────────────────
// Asking for a code
// ──────────────────────────────────────────────────

test('asking for a code emails it and opens the code screen', function () {
    $response = $this->post(localizedRoute('localized.email-code.store', [], 'en'), [
        'email' => '  Ayse@Example.com ',
        'terms' => '1',
        'privacy' => '1',
    ]);

    $response->assertRedirect(RouteHelper::localizedRoute('localized.email-code.show', [], 'en'))
        ->assertSessionHas(EmailCodeController::SESSION_EMAIL, 'ayse@example.com');

    Mail::assertSent(LoginCodeMail::class, fn (LoginCodeMail $mail) => $mail->hasTo('ayse@example.com')
        && preg_match('/^\d{6}$/', $mail->code) === 1
        && $mail->locale === 'en');
});

test('the response is the same whether or not an account exists', function () {
    User::factory()->create(['email' => 'known@example.com', 'language' => 'en']);

    $known = $this->post(localizedRoute('localized.email-code.store', [], 'en'), ['email' => 'known@example.com', 'terms' => '1', 'privacy' => '1']);
    $unknown = $this->post(localizedRoute('localized.email-code.store', [], 'en'), ['email' => 'unknown@example.com', 'terms' => '1', 'privacy' => '1']);

    expect($known->status())->toBe($unknown->status())
        ->and($known->headers->get('Location'))->toBe($unknown->headers->get('Location'));

    Mail::assertSentCount(2);
});

test('an existing account gets the email in its saved language, a new email in the page language', function () {
    User::factory()->create(['email' => 'turkish@example.com', 'language' => 'tr']);

    requestEmailCode('turkish@example.com', 'en');
    requestEmailCode('newcomer@example.com', 'fr');

    Mail::assertSent(LoginCodeMail::class, fn (LoginCodeMail $mail) => $mail->hasTo('turkish@example.com') && $mail->locale === 'tr');
    Mail::assertSent(LoginCodeMail::class, fn (LoginCodeMail $mail) => $mail->hasTo('newcomer@example.com') && $mail->locale === 'fr');
});

test('asking for a code without the consent fields is refused', function () {
    $this->post(localizedRoute('localized.email-code.store', [], 'en'), ['email' => 'ayse@example.com'])
        ->assertSessionHasErrorsIn(EmailCodeController::ERROR_BAG, ['terms', 'privacy'])
        ->assertSessionMissing(EmailCodeController::SESSION_EMAIL);

    Mail::assertNothingSent();
});

test('an invalid email is refused in the code form error bag', function () {
    $this->post(localizedRoute('localized.email-code.store', [], 'en'), ['email' => 'not-an-email', 'terms' => '1', 'privacy' => '1'])
        ->assertSessionHasErrorsIn(EmailCodeController::ERROR_BAG, ['email']);

    Mail::assertNothingSent();
});

test('a second request within a minute shows the cooldown message and sends nothing', function () {
    requestEmailCode('ayse@example.com');

    $this->post(localizedRoute('localized.email-code.store', [], 'en'), ['email' => 'ayse@example.com', 'terms' => '1', 'privacy' => '1'])
        ->assertSessionHasErrorsIn(EmailCodeController::ERROR_BAG, ['email' => 'You can ask for a new code in a few minutes.']);

    Mail::assertSentCount(1);
});

test('the email carries a signed link to this code', function () {
    requestEmailCode('ayse@example.com');

    $mail = Mail::sent(LoginCodeMail::class)->last();

    expect($mail->openUrl)->toContain('/en/email-code/open')
        ->toContain('ticket='.LoginCode::sole()->id)
        ->toContain('signature=')
        ->not->toContain('ayse');
});

// ──────────────────────────────────────────────────
// The code screen
// ──────────────────────────────────────────────────

test('the code screen without a pending email goes back to login', function () {
    $this->get(localizedRoute('localized.email-code.show', [], 'en'))
        ->assertRedirect(RouteHelper::localizedRoute('localized.login', [], 'en'));
});

test('the code screen names the email the code went to', function () {
    requestEmailCode('ayse@example.com');

    $this->get(localizedRoute('localized.email-code.show', [], 'en'))
        ->assertOk()
        ->assertSee('We sent a 6-digit code to ayse@example.com.')
        ->assertSee('autocomplete="one-time-code"', false);
});

test('the code screen uses one real code input that phones can autofill and paste into', function () {
    requestEmailCode('screen@example.com');

    $html = $this->get(localizedRoute('localized.email-code.show', [], 'en'))->getContent();

    expect($html)->toContain('id="code"')
        ->toContain('inputmode="numeric"')
        ->toContain('autocomplete="one-time-code"')
        ->not->toContain('maxlength=')
        ->not->toContain('pattern=')
        ->toContain('<input type="hidden" name="terms" value="1">')
        ->toContain('<input type="hidden" name="privacy" value="1">')
        ->toContain('On your phone, pull down your notifications to see the code.')
        ->toContain('This code expires in 10 minutes.');
});

test('the code input is see-through but not hidden, so a browser agent lists it as a field', function () {
    requestEmailCode('agent@example.com');

    $html = $this->get(localizedRoute('localized.email-code.show', [], 'en'))->getContent();

    preg_match('/<input\s[^>]*id="code"[^>]*>/s', $html, $input);

    expect($input[0])->not->toContain('opacity-0')
        ->not->toContain('type="hidden"')
        ->toContain('text-transparent')
        ->toContain('bg-transparent');
});

test('the resend countdown starts where the server cooldown is', function () {
    requestEmailCode('countdown@example.com');

    $this->get(localizedRoute('localized.email-code.show', [], 'en'))->assertSee('seconds: 180', false);

    Carbon::setTestNow(now()->addSeconds(135));
    $this->get(localizedRoute('localized.email-code.show', [], 'en'))->assertSee('seconds: 45', false);

    Carbon::setTestNow(now()->addSeconds(60));
    $this->get(localizedRoute('localized.email-code.show', [], 'en'))->assertSee('seconds: 0', false);
});

test('a wrong code marks the boxes as wrong when the screen comes back', function () {
    $code = requestEmailCode('red@example.com');

    $this->get(localizedRoute('localized.email-code.show', [], 'en'))->assertSee('hasError: false', false);

    submitEmailCode(wrongCodeFor($code));

    $this->get(localizedRoute('localized.email-code.show', [], 'en'))
        ->assertSee('hasError: true', false)
        ->assertSee('That code is not right. You have 4 tries left.');
});

test('the right code creates a passwordless account with consent, timezone and language', function () {
    $code = requestEmailCode('newcomer@example.com');

    $response = submitEmailCode($code);

    $user = User::where('email', 'newcomer@example.com')->sole();

    $response->assertRedirect(RouteHelper::localizedRoute('localized.dashboard', [], 'en'))
        ->assertSessionMissing(EmailCodeController::SESSION_EMAIL);
    $this->assertAuthenticatedAs($user);

    expect($user->hasPassword())->toBeFalse()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->accepted_terms_at)->not->toBeNull()
        ->and($user->accepted_privacy_at)->not->toBeNull()
        ->and($user->timezone)->toBe('Europe/Paris')
        ->and($user->language)->toBe('en')
        ->and($user->registration_method)->toBe(User::REGISTRATION_EMAIL_CODE);
});

test('a name typed on the register page becomes the new account name', function () {
    $this->post(localizedRoute('localized.email-code.store', [], 'en'), [
        'name' => 'Ayşe Yılmaz',
        'email' => 'named-signup@example.com',
        'terms' => '1',
        'privacy' => '1',
    ]);

    submitEmailCode(Mail::sent(LoginCodeMail::class)->last()->code);

    expect(User::where('email', 'named-signup@example.com')->value('name'))->toBe('Ayşe Yılmaz');
});

test('without a name the new account is named from the email', function () {
    submitEmailCode(requestEmailCode('no-name-given@example.com'));

    expect(User::where('email', 'no-name-given@example.com')->value('name'))->toBe('no-name-given');
});

test('the typed name reaches the account even when the code is typed in another browser', function () {
    $this->post(localizedRoute('localized.email-code.store', [], 'en'), [
        'name' => 'Laptop To Phone',
        'email' => 'cross-browser-name@example.com',
        'terms' => '1',
        'privacy' => '1',
    ]);
    $mail = Mail::sent(LoginCodeMail::class)->last();

    $this->flushSession();
    $this->get($mail->openUrl);
    submitEmailCode($mail->code);

    expect(User::where('email', 'cross-browser-name@example.com')->value('name'))->toBe('Laptop To Phone');
});

test('the typed name survives a resend', function () {
    $this->post(localizedRoute('localized.email-code.store', [], 'en'), [
        'name' => 'Resend Keeps Me',
        'email' => 'resend-name@example.com',
        'terms' => '1',
        'privacy' => '1',
    ]);

    Carbon::setTestNow(now()->addSeconds(181));
    $this->post(localizedRoute('localized.email-code.resend', [], 'en'));

    submitEmailCode(Mail::sent(LoginCodeMail::class)->last()->code);

    expect(User::where('email', 'resend-name@example.com')->value('name'))->toBe('Resend Keeps Me');
});

test('a typed name never renames an existing account', function () {
    User::factory()->create(['email' => 'already-here@example.com', 'name' => 'Original Name', 'language' => 'en']);

    $this->post(localizedRoute('localized.email-code.store', [], 'en'), [
        'name' => 'Someone Else',
        'email' => 'already-here@example.com',
        'terms' => '1',
        'privacy' => '1',
    ]);
    submitEmailCode(Mail::sent(LoginCodeMail::class)->last()->code);

    expect(User::where('email', 'already-here@example.com')->value('name'))->toBe('Original Name');
});

test('a name longer than 255 characters is refused in the code form error bag', function () {
    $this->post(localizedRoute('localized.email-code.store', [], 'en'), [
        'name' => str_repeat('a', 256),
        'email' => 'long-name@example.com',
        'terms' => '1',
        'privacy' => '1',
    ])->assertSessionHasErrorsIn(EmailCodeController::ERROR_BAG, ['name']);

    Mail::assertNothingSent();
});

test('a pasted code with a space works', function () {
    $code = requestEmailCode('paste@example.com');

    submitEmailCode(substr($code, 0, 3).' '.substr($code, 3));

    $this->assertAuthenticated();
});

test('the right code signs in to an existing google account without creating another', function () {
    $existing = User::factory()->googleOAuth()->create(['email' => 'google@example.com', 'language' => 'en']);

    submitEmailCode(requestEmailCode('google@example.com'));

    $this->assertAuthenticatedAs($existing);
    expect(User::where('email', 'google@example.com')->count())->toBe(1);
});

test('the code screen refuses a submission without the consent fields', function () {
    $code = requestEmailCode('noconsent@example.com');

    submitEmailCode($code, ['terms' => '', 'privacy' => ''])
        ->assertSessionHasErrors(['terms', 'privacy']);

    $this->assertGuest();
    expect(User::where('email', 'noconsent@example.com')->exists())->toBeFalse();
});

test('a wrong code says how many tries are left, then that the code no longer works', function () {
    $code = requestEmailCode('wrong@example.com');
    $wrong = wrongCodeFor($code);

    submitEmailCode($wrong)->assertSessionHasErrors(['code' => 'That code is not right. You have 4 tries left.']);
    submitEmailCode($wrong);
    submitEmailCode($wrong);
    submitEmailCode($wrong)->assertSessionHasErrors(['code' => 'That code is not right. You have 1 try left.']);
    submitEmailCode($wrong)->assertSessionHasErrors(['code' => 'This code no longer works. Ask for a new code.']);
    submitEmailCode($code)->assertSessionHasErrors(['code' => 'This code no longer works. Ask for a new code.']);

    $this->assertGuest();
});

test('an expired code says it no longer works', function () {
    $code = requestEmailCode('late@example.com');

    Carbon::setTestNow(now()->addMinutes(11));

    submitEmailCode($code)->assertSessionHasErrors(['code' => 'This code no longer works. Ask for a new code.']);
    $this->assertGuest();
});

test('submitting a code without a pending email goes back to login', function () {
    submitEmailCode('123456')->assertRedirect(RouteHelper::localizedRoute('localized.login', [], 'en'));
    $this->assertGuest();
});

test('a guest piggy bank is saved when a new account signs in by code', function () {
    $code = requestEmailCode('stash@example.com');

    $this->withSession([
        'pending_classic_piggy_bank' => ['name' => 'Code Stashed Bank', 'currency' => 'EUR', 'link' => null, 'details' => null],
    ]);

    submitEmailCode($code)
        ->assertRedirect(RouteHelper::localizedRoute('localized.piggy-banks.index', [], 'en'))
        ->assertSessionHas('success');

    expect(User::where('email', 'stash@example.com')->sole()->piggyBanks()->where('name', 'Code Stashed Bank')->exists())->toBeTrue();
});

test('a guest piggy bank with a savings reminder names the first reminder date after a code sign-in', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-12 08:00:00', 'UTC'));
    $code = requestEmailCode('reminder-stash@example.com');

    $this->withSession([
        'pending_classic_piggy_bank' => ['name' => 'Code Reminder Bank', 'currency' => 'EUR', 'link' => null, 'details' => null, 'classic_reminder_enabled' => '1', 'classic_reminder_amount' => '50.00', 'classic_reminder_frequency' => 'weeks', 'classic_reminder_weekday' => '5'],
    ]);

    submitEmailCode($code)
        ->assertSessionHas('success', __('classic_piggy_bank_created_with_reminder', ['date' => 'Friday 16 October']));
});

test('a guest draft saved under the email is claimed when the account is created by code', function () {
    $draft = PiggyBankDraft::create([
        'user_id' => null,
        'email' => 'drafter@example.com',
        'name' => 'Guest draft',
        'currency' => 'EUR',
        'strategy' => 'enter-saving-amount',
        'frequency' => 'months',
        'price' => 400.0,
        'preview_image' => 'images/piggy_banks/default_piggy_bank.png',
        'step1_data' => [],
        'step3_data' => [],
        'payment_schedule' => [],
    ]);

    submitEmailCode(requestEmailCode('drafter@example.com'));

    expect($draft->fresh()->user_id)->toBe(User::where('email', 'drafter@example.com')->value('id'));
});

// ──────────────────────────────────────────────────
// Resending and changing the email
// ──────────────────────────────────────────────────

test('resending after the cooldown emails a new code and the old one stops working', function () {
    $first = requestEmailCode('resend@example.com');

    Carbon::setTestNow(now()->addSeconds(181));

    $this->post(localizedRoute('localized.email-code.resend', [], 'en'))
        ->assertRedirect(RouteHelper::localizedRoute('localized.email-code.show', [], 'en'))
        ->assertSessionHas('status', 'We sent you a new code.');

    $second = Mail::sent(LoginCodeMail::class)->last()->code;

    if ($first !== $second) {
        submitEmailCode($first)->assertSessionHasErrors('code');
    }

    submitEmailCode($second);
    $this->assertAuthenticated();
});

test('resending inside the cooldown shows the cooldown message', function () {
    requestEmailCode('tooquick@example.com');

    $this->post(localizedRoute('localized.email-code.resend', [], 'en'))
        ->assertSessionHasErrors(['email' => 'You can ask for a new code in a few minutes.']);

    Mail::assertSentCount(1);
});

test('change email forgets the pending email and the login page stays put', function () {
    requestEmailCode('change@example.com');

    $this->get(localizedRoute('localized.email-code.change', [], 'en'))
        ->assertRedirect(RouteHelper::localizedRoute('localized.login', [], 'en'))
        ->assertSessionMissing(EmailCodeController::SESSION_EMAIL);

    $this->get(localizedRoute('localized.login', [], 'en'))->assertOk();
});

// ──────────────────────────────────────────────────
// Coming back after the tab closed
// ──────────────────────────────────────────────────

test('login and register send a visitor with a live code back to the code screen', function (string $page) {
    requestEmailCode('back@example.com');

    $this->get(localizedRoute($page, [], 'en'))
        ->assertRedirect(RouteHelper::localizedRoute('localized.email-code.show', [], 'en'));
})->with(['localized.login', 'localized.register']);

test('the password form is never redirected to the code screen', function (string $page) {
    requestEmailCode('password@example.com');

    $this->get(localizedRoute($page, [], 'en').'?password=1')->assertOk();
})->with(['localized.login', 'localized.register']);

test('a pending email whose code expired is forgotten instead of followed', function () {
    requestEmailCode('stale@example.com');

    Carbon::setTestNow(now()->addMinutes(11));

    $this->get(localizedRoute('localized.login', [], 'en'))
        ->assertOk()
        ->assertSessionMissing(EmailCodeController::SESSION_EMAIL);
});

test('the email link opens the code screen in a browser that never saw the first step', function () {
    $code = requestEmailCode('otherbrowser@example.com');
    $openUrl = Mail::sent(LoginCodeMail::class)->last()->openUrl;

    $this->flushSession();

    $this->get($openUrl)
        ->assertRedirect(RouteHelper::localizedRoute('localized.email-code.show', [], 'en'))
        ->assertSessionHas(EmailCodeController::SESSION_EMAIL, 'otherbrowser@example.com');

    submitEmailCode($code, ['timezone' => 'America/New_York']);

    $user = User::where('email', 'otherbrowser@example.com')->sole();
    $this->assertAuthenticatedAs($user);

    expect($user->accepted_terms_at)->not->toBeNull()
        ->and($user->accepted_privacy_at)->not->toBeNull()
        ->and($user->timezone)->toBe('America/New_York');
});

test('a tampered, expired or used email link goes to login with a message', function (string $case) {
    $code = requestEmailCode('link@example.com');
    $openUrl = Mail::sent(LoginCodeMail::class)->last()->openUrl;

    if ($case === 'tampered') {
        $openUrl = str_replace('ticket='.LoginCode::sole()->id, 'ticket=999', $openUrl);
    } elseif ($case === 'expired') {
        Carbon::setTestNow(now()->addMinutes(11));
    } else {
        submitEmailCode($code);
        $this->post(localizedRoute('localized.logout', [], 'en'));
    }

    $this->flushSession();

    $this->get($openUrl)
        ->assertRedirect(RouteHelper::localizedRoute('localized.login', [], 'en'))
        ->assertSessionHas('error', 'This link has expired. Ask for a new code.')
        ->assertSessionMissing(EmailCodeController::SESSION_EMAIL);
})->with(['tampered', 'expired', 'used']);

test('a link to an unsigned ticket is refused', function () {
    requestEmailCode('unsigned@example.com');
    $this->flushSession();

    $this->get(localizedRoute('localized.email-code.open', ['ticket' => LoginCode::sole()->id], 'en'))
        ->assertRedirect(RouteHelper::localizedRoute('localized.login', [], 'en'))
        ->assertSessionHas('error');
});

test('a suspended account that signs in by code is sent back to login and sees why', function () {
    User::factory()->suspended()->create(['email' => 'suspended@example.com', 'language' => 'en']);

    submitEmailCode(requestEmailCode('suspended@example.com'));

    $this->followingRedirects()
        ->get(localizedRoute('localized.dashboard', [], 'en'))
        ->assertSeeText(__('account_suspended_message', [], 'en'));

    $this->assertGuest();
});

test('every new string exists in every locale', function (string $key) {
    foreach (['en', 'tr', 'fr'] as $locale) {
        expect(json_decode(file_get_contents(base_path("lang/{$locale}.json")), true))->toHaveKey($key);
    }
})->with([
    'login_code_button', 'By continuing, you agree to our :terms and :privacy.', 'email_code_button',
    'email_code_verify_title', 'email_code_sent_to', 'email_code_label', 'email_code_submit', 'email_code_spam',
    'email_code_resend', 'email_code_change', 'email_code_resent', 'email_code_wrong_one', 'email_code_wrong_many',
    'email_code_used_up', 'email_code_link_expired', 'email_code_notification_hint', 'email_code_resend_in',
]);

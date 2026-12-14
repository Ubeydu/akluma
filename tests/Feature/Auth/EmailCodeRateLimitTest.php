<?php

use App\Helpers\RouteHelper;
use App\Http\Controllers\Auth\EmailCodeController;
use App\Mail\LoginCodeMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    app()->setLocale('en');
    Mail::fake();
});

function askForCode(string $email): TestResponse
{
    return test()->post(localizedRoute('localized.email-code.store', [], 'en'), [
        'email' => $email,
        'terms' => '1',
        'privacy' => '1',
    ]);
}

function typeCode(string $code): TestResponse
{
    return test()->post(localizedRoute('localized.email-code.verify', [], 'en'), [
        'code' => $code,
        'terms' => '1',
        'privacy' => '1',
        'timezone' => 'UTC',
    ]);
}

test('busy traffic on other routes from the same IP does not block entering a code', function () {
    // Plain throttle:N,M routes share one counter per IP. Before #592 used named limiters,
    // these hits would have pushed the code check past its limit and shown a bare 429.
    foreach (range(1, 11) as $i) {
        $this->get(route('auth.google.redirect'));
    }

    foreach (range(1, 15) as $i) {
        askForCode("busy{$i}@example.com");
    }

    $code = Mail::sent(LoginCodeMail::class)->last()->code;

    typeCode($code)->assertRedirect()->assertSessionHasNoErrors();
    $this->assertAuthenticated();
});

test('the 21st code request in an hour from one IP gets a message, not a 429 page', function () {
    foreach (range(1, 20) as $i) {
        askForCode("limit{$i}@example.com")->assertRedirect();
    }

    askForCode('limit21@example.com')
        ->assertRedirect()
        ->assertSessionHasErrorsIn(EmailCodeController::ERROR_BAG, ['email' => 'Too many requests. Please wait a little and try again.']);

    Mail::assertSentCount(20);
});

test('the 11th code check in a minute gets a message on the code screen, not a 429 page', function () {
    $code = (function () {
        askForCode('tries@example.com');

        return Mail::sent(LoginCodeMail::class)->last()->code;
    })();
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, 10) as $i) {
        typeCode($wrong);
    }

    $this->from(localizedRoute('localized.email-code.show', [], 'en'))
        ->post(localizedRoute('localized.email-code.verify', [], 'en'), ['code' => $code, 'terms' => '1', 'privacy' => '1'])
        ->assertRedirect(localizedRoute('localized.email-code.show', [], 'en'))
        ->assertSessionHasErrors(['code' => 'Too many tries. Wait a minute and try again.']);

    $this->assertGuest();
});

test('an email link opened over the limit goes to login with a message', function () {
    foreach (range(1, 20) as $i) {
        askForCode("open{$i}@example.com");
    }

    $this->get(Mail::sent(LoginCodeMail::class)->last()->openUrl)
        ->assertRedirect(RouteHelper::localizedRoute('localized.login', [], 'en'))
        ->assertSessionHas('error', 'Too many requests. Please wait a little and try again.');
});

test('the limit messages exist in every locale', function (string $key) {
    foreach (['en', 'tr', 'fr'] as $locale) {
        expect(json_decode(file_get_contents(base_path("lang/{$locale}.json")), true))->toHaveKey($key);
    }
})->with(['email_code_too_many_requests', 'email_code_too_many_tries']);

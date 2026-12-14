<?php

use App\Models\User;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\Rules\Password;

beforeEach(function () {
    app()->setLocale('en');
});

afterEach(function () {
    // Password::defaults() is static, so put back Laravel's own default for later tests.
    Password::defaults(fn () => Password::min(8));
});

function resetPasswordPage(): TestResponse
{
    return test()->get(localizedRoute('localized.password.reset', ['token' => 'token-592'], 'en').'?email=ayse@example.com');
}

test('the reset page lists today\'s single rule and the match line, with the matching passwordrules hint', function () {
    resetPasswordPage()
        ->assertOk()
        ->assertSee('At least 8 characters')
        ->assertSee('Passwords match')
        ->assertDontSee('At least one number')
        ->assertDontSee('Upper and lower case letters')
        ->assertSee('passwordrules="minlength: 8;"', false);
});

test('the checklist and the hint follow Password::defaults() when the rules change', function () {
    Password::defaults(fn () => Password::min(10)->mixedCase()->numbers()->symbols());

    resetPasswordPage()
        ->assertOk()
        ->assertSee('At least 10 characters')
        ->assertDontSee('At least 8 characters')
        ->assertSee('Upper and lower case letters')
        ->assertDontSee('At least one letter')
        ->assertSee('At least one number')
        ->assertSee('At least one symbol')
        ->assertSee('passwordrules="minlength: 10; required: lower; required: upper; required: digit; required: special;"', false);
});

test('a leaked-password rule shows as a plain line without a live check', function () {
    Password::defaults(fn () => Password::min(8)->uncompromised());

    resetPasswordPage()->assertSee('Not found in known data leaks');
});

test('a minimum of one character reads in the singular', function () {
    Password::defaults(fn () => Password::min(1));

    resetPasswordPage()
        ->assertSee('At least 1 character')
        ->assertDontSee('At least 1 characters');
});

test('the reset page gives both password fields a show and hide toggle', function () {
    $html = resetPasswordPage()->getContent();

    expect(substr_count($html, 'aria-label="Show password"'))->toBe(2)
        ->and($html)->toContain('aria-controls="password"')
        ->and($html)->toContain('aria-controls="password_confirmation"')
        ->and(substr_count($html, 'autocomplete="new-password"'))->toBe(2);
});

test('a server error under a field is set to hide once the user types in that field again', function () {
    $resetUrl = localizedRoute('localized.password.reset', ['token' => 'token-592'], 'en').'?email=ayse@example.com';

    $this->from($resetUrl)
        ->followingRedirects()
        ->post(localizedRoute('localized.password.reset.store', [], 'en'), [
            'token' => 'token-592',
            'email' => 'ayse@example.com',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])
        ->assertOk()
        ->assertSee('The password field must be at least 8 characters.')
        ->assertSee('x-init="$el.parentElement.addEventListener(\'input\', () => edited = true)" x-show="! edited"', false);
});

test('the confirm password page has the toggle but no checklist and no rules hint', function () {
    $user = User::factory()->create(['language' => 'en']);

    $this->actingAs($user)
        ->get(localizedRoute('localized.password.confirm', [], 'en'))
        ->assertOk()
        ->assertSee('aria-label="Show password"', false)
        ->assertSee('autocomplete="current-password"', false)
        ->assertDontSee('At least 8 characters')
        ->assertDontSee('passwordrules=', false);
});

test('the sign-in pages use the new layout with the wordmark', function () {
    $this->get(localizedRoute('localized.password.request', [], 'en'))
        ->assertOk()
        ->assertSee('bg-akluma-lavender', false)
        ->assertSee('<span class="text-[28px] leading-none font-semibold tracking-tight" aria-hidden="true">'.e(config('app.name')).'</span>', false);
});

test('the verify email page still renders for an unverified user', function () {
    $user = User::factory()->unverified()->create(['language' => 'en']);

    $this->actingAs($user)
        ->get(localizedRoute('localized.verification.notice', [], 'en'))
        ->assertOk()
        ->assertSee('Check your email');
});

test('the toggle and checklist strings exist in every locale', function (string $key) {
    foreach (['en', 'tr', 'fr'] as $locale) {
        expect(json_decode(file_get_contents(base_path("lang/{$locale}.json")), true))->toHaveKey($key);
    }
})->with([
    'password_show', 'password_hide', 'password_rule_min_one', 'password_rule_min_many', 'password_rule_letters',
    'password_rule_mixed_case', 'password_rule_numbers', 'password_rule_symbols', 'password_rule_uncompromised',
    'password_rule_match',
]);

test('"Passwords match" sits under the confirmation field, outside the rules list', function (string $page, string $password, string $confirmation) {
    if ($page === 'profile') {
        $this->actingAs(User::factory()->create(['language' => 'en']));
        $html = $this->get('/en/profile')->getContent();
    } elseif ($page === 'register') {
        $html = $this->get('/en/register?password=1')->getContent();
    } else {
        $html = resetPasswordPage()->getContent();
    }

    preg_match('/<ul\s+id="'.$password.'-rules".*?<\/ul>/s', $html, $rulesList);

    expect($rulesList[0] ?? '')->toContain('At least 8 characters')
        ->not->toContain('Passwords match')
        ->and(strpos($html, 'id="'.$confirmation.'"'))->toBeLessThan(strpos($html, 'id="'.$confirmation.'-match"'))
        ->and(substr_count($html, 'Passwords match'))->toBe(1);
})->with([
    'register' => ['register', 'password', 'password_confirmation'],
    'reset' => ['reset', 'password', 'password_confirmation'],
    'profile' => ['profile', 'update_password_password', 'update_password_password_confirmation'],
]);

test('Create account and Reset Password wait for the password checks', function (string $page) {
    $html = $page === 'register' ? $this->get('/en/register?password=1')->getContent() : resetPasswordPage()->getContent();

    expect($html)->toContain("passwordForm({ checklist: 'password-rules', password: 'password', confirm: 'password_confirmation' })")
        ->toContain('x-bind:disabled="! ready"');
})->with(['register', 'reset']);

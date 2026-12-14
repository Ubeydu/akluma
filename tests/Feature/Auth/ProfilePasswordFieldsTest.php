<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    app()->setLocale('en');
});

test('a password account gets show and hide toggles on all its profile password fields', function () {
    $user = User::factory()->create(['language' => 'en']);

    $html = $this->actingAs($user)->get('/en/profile')->assertOk()->getContent();

    expect($html)->toContain('aria-controls="update_password_current_password"')
        ->toContain('aria-controls="update_password_password"')
        ->toContain('aria-controls="update_password_password_confirmation"')
        ->toContain('aria-controls="password"');
});

test('only the new password on the profile gets the checklist and the rules hint', function () {
    $user = User::factory()->create(['language' => 'en']);

    $html = $this->actingAs($user)->get('/en/profile')->assertOk()->getContent();

    expect($html)->toContain('id="update_password_password-rules"')
        ->toContain('At least 8 characters')
        ->toContain('Passwords match')
        ->and(substr_count($html, 'passwordrules='))->toBe(1)
        ->and(preg_match('/<input[^>]*id="update_password_password"[^>]*>/', $html, $newPassword))->toBe(1)
        ->and($newPassword[0])->toContain('passwordrules="minlength: 8;"')
        ->and($newPassword[0])->toContain('autocomplete="new-password"');
});

test('the delete account password keeps current-password autocomplete', function () {
    $user = User::factory()->create(['language' => 'en']);

    $html = $this->actingAs($user)->get('/en/profile')->assertOk()->getContent();

    expect(preg_match('/<input[^>]*id="password"[^>]*>/', $html, $deletePassword))->toBe(1)
        ->and($deletePassword[0])->toContain('autocomplete="current-password"')
        ->and($deletePassword[0])->not->toContain('passwordrules=');
});

test('the profile intro no longer repeats the minimum length', function () {
    $user = User::factory()->create(['language' => 'en']);

    $this->actingAs($user)->get('/en/profile')
        ->assertSee('Ensure your account is using a long, random password to stay secure.')
        ->assertDontSee('Minimum 8 characters.');
});

test('a passwordless account sees no password fields on the profile', function () {
    $user = User::factory()->googleOAuth()->create(['language' => 'en']);

    $this->actingAs($user)->get('/en/profile')
        ->assertOk()
        ->assertDontSee('aria-controls="update_password_password"', false)
        ->assertDontSee('aria-controls="password"', false);
});

test('changing the password still works through the new fields', function () {
    $user = User::factory()->create(['language' => 'en']);

    $this->actingAs($user)
        ->from('/en/profile')
        ->put(localizedRoute('localized.password.update', [], 'en'), [
            'current_password' => 'password',
            'password' => 'new-password-592',
            'password_confirmation' => 'new-password-592',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/en/profile');

    expect(Hash::check('new-password-592', $user->fresh()->password))->toBeTrue();
});

test('the shorter intro exists in turkish and french', function () {
    foreach (['tr', 'fr'] as $locale) {
        expect(json_decode(file_get_contents(base_path("lang/{$locale}.json")), true))
            ->toHaveKey('Ensure your account is using a long, random password to stay secure.')
            ->not->toHaveKey('Ensure your account is using a long, random password to stay secure. Minimum 8 characters.');
    }
});

test('the three profile password fields are required and Save waits for the checks', function () {
    $user = User::factory()->create(['language' => 'en']);

    $html = $this->actingAs($user)->get('/en/profile')->getContent();

    foreach (['update_password_current_password', 'update_password_password', 'update_password_password_confirmation'] as $id) {
        expect(preg_match('/<input[^>]*id="'.$id.'"[^>]*>/', $html, $field))->toBe(1)
            ->and($field[0])->toContain('required');
    }

    expect($html)->toContain("passwordForm({ checklist: 'update_password_password-rules', password: 'update_password_password', confirm: 'update_password_password_confirmation', required: ['update_password_current_password'] })")
        ->toContain('x-bind:disabled="! ready"')
        ->toContain('data-tests="[&quot;min&quot;]"')
        ->toContain('data-min="8"');
});

test('the profile only scrolls to the password section when it has something to show', function () {
    $user = User::factory()->create(['language' => 'en']);

    expect($this->actingAs($user)->get('/en/profile')->getContent())->not->toContain('scrollIntoView');
});

test('a failed password change scrolls to the section and focuses the first field with an error', function () {
    $user = User::factory()->create(['language' => 'en']);

    $this->actingAs($user)
        ->from('/en/profile')
        ->followingRedirects()
        ->put(localizedRoute('localized.password.update', [], 'en'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password-592',
            'password_confirmation' => 'different-592',
        ])
        ->assertSee('scrollIntoView', false)
        ->assertSee("document.getElementById('update_password_current_password')?.focus({ preventScroll: true })", false);
});

test('a successful password change scrolls to the section so "Saved." is seen', function () {
    $user = User::factory()->create(['language' => 'en']);

    $this->actingAs($user)
        ->from('/en/profile')
        ->followingRedirects()
        ->put(localizedRoute('localized.password.update', [], 'en'), [
            'current_password' => 'password',
            'password' => 'new-password-592',
            'password_confirmation' => 'new-password-592',
        ])
        ->assertSee('scrollIntoView', false)
        ->assertSee('Saved.')
        ->assertDontSee('?.focus({ preventScroll: true })', false);
});

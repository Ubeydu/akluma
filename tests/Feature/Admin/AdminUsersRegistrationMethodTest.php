<?php

use App\Models\User;

/**
 * The Account column cell for one user's row on the admin users list, as plain text.
 */
function accountCellFor(User $viewer, User $user): string
{
    $html = test()->actingAs($viewer)->get('/admin/users?search='.urlencode($user->email))->assertOk()->getContent();

    preg_match('/<span[^>]*title="Signed up with">.*?<\/td>/s', $html, $matches);

    return trim(preg_replace('/\s+/', ' ', strip_tags($matches[0] ?? '')));
}

test('the users list has an Account column after User', function () {
    $admin = User::factory()->admin()->create();

    $html = $this->actingAs($admin)->get('/admin/users')->assertOk()->getContent();

    expect(strpos($html, '>User</th>'))->toBeLessThan(strpos($html, '>Account</th>'))
        ->and(strpos($html, '>Account</th>'))->toBeLessThan(strpos($html, '>Joined</th>'))
        ->and($html)->not->toContain('title="Google sign-in"');
});

test('the Account column shows how each account was created', function (?string $method, array $attributes, string $cell) {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(array_merge([
        'email' => 'account-'.($method ?? 'none').'@example.com',
        'registration_method' => $method,
        'email_verified_at' => '2026-10-06 10:00:00',
    ], $attributes));

    expect(accountCellFor($admin, $user))->toBe($cell);
})->with([
    'email code, no password' => [User::REGISTRATION_EMAIL_CODE, ['password' => null, 'google_id' => null], 'Email code Verified: Oct 6, 2026'],
    'google' => [User::REGISTRATION_GOOGLE, ['password' => null, 'google_id' => 'g-1'], 'Google'],
    'password, linked google later' => [User::REGISTRATION_PASSWORD, ['google_id' => 'g-2'], 'Password Also: Google'],
    'google, set a password later' => [User::REGISTRATION_GOOGLE, ['google_id' => 'g-3'], 'Google Also: Password'],
    'email code, set a password later' => [User::REGISTRATION_EMAIL_CODE, ['google_id' => null], 'Email code Also: Password Verified: Oct 6, 2026'],
    'unknown, both ways in' => [null, ['google_id' => 'g-4'], 'Unknown Has: Google, Password'],
    'password, later turned off' => [User::REGISTRATION_PASSWORD, ['password' => null, 'google_id' => null], 'Password Password removed Verified: Oct 6, 2026'],
    'password, still has it' => [User::REGISTRATION_PASSWORD, ['google_id' => null], 'Password Verified: Oct 6, 2026'],
]);

test('an unverified password account says so in the Account column', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->unverified()->create([
        'email' => 'unverified-account@example.com',
        'registration_method' => User::REGISTRATION_PASSWORD,
        'google_id' => null,
    ]);

    expect(accountCellFor($admin, $user))->toBe('Password Not verified');
});

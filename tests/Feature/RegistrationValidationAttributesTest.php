<?php

use App\Models\User;

/**
 * Registration validation messages name each field the way the form does (#685).
 *
 * Until #685 the French and Turkish `attributes` arrays had no entry for email, terms or
 * privacy (nor password in French), so Laravel printed the raw input name: "Le champ terms
 * doit être accepté.", "email zaten alınmış." The Turkish `name` read as the name of a
 * purchase. Messages are asserted as literal text per locale, never through the same key
 * (#483). The checkbox messages cannot be reached in the browser while the Register button
 * stays disabled, but the server rule is the real guard.
 */
it('names the registration fields in validation messages', function (string $locale, string $slug, array $expected) {
    $existing = User::factory()->create(['email' => 'taken@example.com']);

    $this->post("/$locale/$slug", [
        'name' => '',
        'email' => $existing->email,
        'password' => 'password1',
        'password_confirmation' => 'password2',
    ])->assertSessionHasErrors($expected)
        ->assertSessionDoesntHaveErrors('password');
})->with([
    'en' => ['en', 'register', [
        'name' => 'The name field is required.',
        'email' => 'The email has already been taken.',
        'password_confirmation' => 'The passwords do not match.',
        'terms' => 'The Terms of Service field must be accepted.',
        'privacy' => 'The Privacy Policy field must be accepted.',
    ]],
    'fr' => ['fr', 'inscription', [
        'name' => 'Le champ nom est obligatoire.',
        'email' => 'La valeur du champ e-mail est déjà utilisée.',
        'password_confirmation' => 'Les mots de passe ne correspondent pas.',
        'terms' => 'Le champ conditions d’utilisation doit être accepté.',
        'privacy' => 'Le champ politique de confidentialité doit être accepté.',
    ]],
    'tr' => ['tr', 'kayit-ol', [
        'name' => 'İsim gerekli.',
        'email' => 'E-posta zaten alınmış.',
        'password_confirmation' => 'Şifreler eşleşmiyor.',
        'terms' => 'Hizmet Şartları alanı kabul edilmelidir.',
        'privacy' => 'Gizlilik Politikası alanı kabul edilmelidir.',
    ]],
]);

it('names the email field when the address is invalid', function (string $locale, string $slug, string $expected) {
    $this->post("/$locale/$slug", [
        'name' => 'Test User',
        'email' => 'abc',
        'password' => 'password1',
        'password_confirmation' => 'password1',
        'terms' => true,
        'privacy' => true,
    ])->assertSessionHasErrors(['email' => $expected]);
})->with([
    'en' => ['en', 'register', 'The email field must be a valid email address.'],
    'fr' => ['fr', 'inscription', 'Le champ e-mail doit être une adresse e-mail valide.'],
    'tr' => ['tr', 'kayit-ol', 'E-posta geçerli bir e-posta adresi olmalıdır.'],
]);

/*
 * A mismatch is filed under the second password field, where the typo is, on all three
 * forms that ask for a password twice. Until #685 the `confirmed` rule filed it under the
 * first field. Rules about the password itself stay on the first field.
 */
it('shows a password mismatch under the second field on password reset', function (string $locale, string $slug, string $expected) {
    $user = User::factory()->create();

    $this->post("/$locale/$slug", [
        'token' => 'any-token',
        'email' => $user->email,
        'password' => 'password1',
        'password_confirmation' => 'password2',
    ])->assertSessionHasErrors(['password_confirmation' => $expected])
        ->assertSessionDoesntHaveErrors('password');
})->with([
    'en' => ['en', 'reset-password', 'The passwords do not match.'],
    'fr' => ['fr', 'enregistrer-nouveau-mot-de-passe', 'Les mots de passe ne correspondent pas.'],
    'tr' => ['tr', 'yeni-sifre-kaydet', 'Şifreler eşleşmiyor.'],
]);

it('shows a password mismatch under the second field on the profile password form', function (string $locale, string $slug, string $expected) {
    $user = User::factory()->create(['language' => $locale]);

    $this->actingAs($user)
        ->from("/$locale/profile")
        ->put("/$locale/$slug", [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'other-password',
        ])->assertSessionHasErrorsIn('updatePassword', ['password_confirmation' => $expected]);

    expect(session('errors')->getBag('updatePassword')->has('password'))->toBeFalse();
})->with([
    'en' => ['en', 'password', 'The passwords do not match.'],
    'fr' => ['fr', 'mot-de-passe', 'Les mots de passe ne correspondent pas.'],
    'tr' => ['tr', 'sifre', 'Şifreler eşleşmiyor.'],
]);

it('still refuses a request that leaves out the second password field', function () {
    $this->post('/en/register', [
        'name' => 'Test User',
        'email' => 'noconfirm@example.com',
        'password' => 'password1',
        'terms' => true,
        'privacy' => true,
    ])->assertSessionHasErrors(['password_confirmation' => 'The passwords do not match.']);

    $this->assertDatabaseMissing('users', ['email' => 'noconfirm@example.com']);
});

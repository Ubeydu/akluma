<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

function runRegistrationMethodBackfill(): void
{
    $migration = require database_path('migrations/2026_10_02_190344_backfill_registration_method_on_users_table.php');

    $migration->up();
}

/**
 * A user row as it looked before #592: no registration_method, with the given
 * google_id and password columns written directly.
 */
function legacyRegistrationRow(?string $googleId, ?string $password): User
{
    $user = User::factory()->create();

    DB::table('users')->where('id', $user->id)->update([
        'google_id' => $googleId,
        'password' => $password,
        'registration_method' => null,
    ]);

    return $user;
}

test('a google_id with no password is backfilled as google', function () {
    $user = legacyRegistrationRow('google-123', null);

    runRegistrationMethodBackfill();

    expect($user->fresh()->registration_method)->toBe(User::REGISTRATION_GOOGLE);
});

test('a password with no google_id is backfilled as password', function () {
    $user = legacyRegistrationRow(null, bcrypt('secret-password'));

    runRegistrationMethodBackfill();

    expect($user->fresh()->registration_method)->toBe(User::REGISTRATION_PASSWORD);
});

test('a row with both a google_id and a password stays unknown', function () {
    $user = legacyRegistrationRow('google-456', bcrypt('secret-password'));

    runRegistrationMethodBackfill();

    expect($user->fresh()->registration_method)->toBeNull();
});

test('the backfill never overwrites a value that is already set', function () {
    $user = legacyRegistrationRow(null, null);
    DB::table('users')->where('id', $user->id)->update(['registration_method' => User::REGISTRATION_EMAIL_CODE]);

    $google = legacyRegistrationRow('google-789', null);
    DB::table('users')->where('id', $google->id)->update(['registration_method' => User::REGISTRATION_EMAIL_CODE]);

    runRegistrationMethodBackfill();

    expect($user->fresh()->registration_method)->toBe(User::REGISTRATION_EMAIL_CODE)
        ->and($google->fresh()->registration_method)->toBe(User::REGISTRATION_EMAIL_CODE);
});

test('a second run changes nothing', function () {
    $google = legacyRegistrationRow('google-321', null);
    $password = legacyRegistrationRow(null, bcrypt('secret-password'));

    runRegistrationMethodBackfill();
    runRegistrationMethodBackfill();

    expect($google->fresh()->registration_method)->toBe(User::REGISTRATION_GOOGLE)
        ->and($password->fresh()->registration_method)->toBe(User::REGISTRATION_PASSWORD);
});

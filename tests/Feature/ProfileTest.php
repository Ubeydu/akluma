<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get('/en/profile');

    $response->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/en/profile', [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/en/profile');

    $user->refresh();

    $this->assertSame('Test User', $user->name);
    $this->assertSame('test@example.com', $user->email);
    $this->assertNull($user->email_verified_at);
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/en/profile', [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/en/profile');

    $this->assertNotNull($user->refresh()->email_verified_at);
});

test('user can delete their account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete('/en/profile', [
            'password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/en');

    $this->assertGuest();
    $this->assertNull($user->fresh());
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from('/en/profile')
        ->delete('/en/profile', [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrorsIn('userDeletion', 'password')
        ->assertRedirect('/en/profile');

    $this->assertNotNull($user->fresh());
});

test('deleting account purges password reset tokens for that email', function () {
    $user = User::factory()->create();

    DB::table('password_reset_tokens')->insert([
        'email' => $user->email,
        'token' => 'fake-token-hash',
        'created_at' => now(),
    ]);

    $this->actingAs($user)
        ->delete('/en/profile', ['password' => 'password'])
        ->assertSessionHasNoErrors();

    expect(
        DB::table('password_reset_tokens')
            ->where('email', $user->email)
            ->count()
    )->toBe(0);
});

test('a plain notification preferences submit saves and returns to the profile page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/en/preferences/update', ['email_notifications' => 'on'])
        ->assertRedirect('/en/profile')
        ->assertSessionHas('status', 'preferences-updated');

    expect($user->fresh()->notification_preferences['email']['enabled'])->toBeTrue();
});

test('a background notification preferences save answers with JSON', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/en/preferences/update', [], ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertOk()
        ->assertJson(['success' => true]);

    expect($user->fresh()->notification_preferences['email']['enabled'])->toBeFalse();
});

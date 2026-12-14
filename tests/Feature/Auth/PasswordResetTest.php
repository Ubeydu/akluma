<?php

use App\Models\User;
use App\Notifications\LocalizedResetPassword;
use Illuminate\Support\Facades\Notification;

test('reset password link screen can be rendered', function () {
    $response = $this->get('/en/forgot-password');

    $response->assertStatus(200);
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/en/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, LocalizedResetPassword::class);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/en/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, LocalizedResetPassword::class, function ($notification) {
        $response = $this->get('/en/reset-password/'.$notification->token);

        $response->assertStatus(200);

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/en/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, LocalizedResetPassword::class, function ($notification) use ($user) {
        $response = $this->post('/en/reset-password', [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/en/login?password=1');

        return true;
    });
});

test('forgot password page carries noindex and stays out of the sitemap', function () {
    $this->get('/en/forgot-password')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex, nofollow">', false);

    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertDontSee(url('/en/forgot-password'), false)
        ->assertDontSee(url('/tr/sifremi-unuttum'), false)
        ->assertDontSee(url('/fr/mot-de-passe-oublie'), false)
        ->assertSee(url('/en/login'), false);
});

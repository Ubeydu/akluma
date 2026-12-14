<?php

test('registration screen opens on the email code form', function () {
    $this->get('/en/register')
        ->assertOk()
        ->assertSee('Email me a code')
        ->assertDontSee('name="password"', false);
});

test('registration screen shows the password form with ?password=1', function () {
    $this->get('/en/register?password=1')
        ->assertOk()
        ->assertSee('name="password"', false)
        ->assertDontSee('Email me a code');
});

test('new users can register', function () {
    $response = $this->post('/en/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => true,
        'privacy' => true,
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect('/en/dashboard');
});

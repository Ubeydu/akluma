<?php

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\GuestChatService;

/**
 * Guests in the support chat (#771): the first message needs an email, the honeypot refuses
 * bots, and the cookie is the only way back to the conversation.
 */
function startGuestChat(array $overrides = []): array
{
    return [
        'body' => 'Is Akluma free?',
        'email' => 'guest@example.com',
        'page' => '/en',
        ...$overrides,
    ];
}

it('shows a guest without a cookie an empty chat', function () {
    $this->getJson(route('chat.messages.index'))
        ->assertOk()
        ->assertExactJson(['started' => false, 'messages' => [], 'founder_online_until' => null]);
});

it('starts a guest conversation and sets the cookie', function () {
    $response = $this->withSession(['locale' => 'tr'])
        ->postJson(route('chat.guest.start'), startGuestChat())
        ->assertCreated()
        ->assertJsonPath('data.body', 'Is Akluma free?')
        ->assertCookie(GuestChatService::COOKIE_NAME);

    $token = $response->getCookie(GuestChatService::COOKIE_NAME)->getValue();
    $conversation = ChatConversation::sole();

    expect($conversation->isGuest())->toBeTrue()
        ->and($conversation->guest_email)->toBe('guest@example.com')
        ->and($conversation->guest_token_hash)->toBe(GuestChatService::hash($token))
        ->and($conversation->locale)->toBe('tr')
        ->and($conversation->opened_from_route)->toBe('localized.welcome')
        ->and($conversation->messages()->count())->toBe(1);
});

it('marks the cookie HttpOnly and keeps it for a year', function () {
    $cookie = $this->postJson(route('chat.guest.start'), startGuestChat())
        ->getCookie(GuestChatService::COOKIE_NAME, decrypt: false);

    expect($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getExpiresTime())->toBeGreaterThan(now()->addDays(364)->getTimestamp());
});

it('lets the guest read and continue the conversation with the cookie', function () {
    $token = 'guest-token';
    $conversation = ChatConversation::factory()->guest($token)->create();
    $reply = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create();

    $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, $token)
        ->getJson(route('chat.messages.index'))
        ->assertJsonPath('started', true)
        ->assertJsonPath('messages.*.id', [$reply->id]);

    $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, $token)
        ->postJson(route('chat.messages.store'), ['body' => 'Thanks'])
        ->assertCreated();

    expect($conversation->messages()->count())->toBe(2);
});

it('never shows a guest another conversation', function () {
    ChatConversation::factory()->guest('token-a')->create();
    $other = ChatConversation::factory()->guest('token-b')->create();
    ChatMessage::factory()->for($other, 'conversation')->create(['body' => 'Private']);
    $user = ChatConversation::factory()->create();
    ChatMessage::factory()->for($user, 'conversation')->create(['body' => 'Also private']);

    $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, 'token-a')
        ->getJson(route('chat.messages.index'))
        ->assertJsonPath('started', true)
        ->assertJsonCount(0, 'messages');
});

it('treats an unknown cookie as no conversation', function () {
    ChatConversation::factory()->guest('real-token')->create();

    $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, 'forged-token')
        ->getJson(route('chat.messages.index'))
        ->assertExactJson(['started' => false, 'messages' => [], 'founder_online_until' => null]);

    $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, 'forged-token')
        ->postJson(route('chat.messages.store'), ['body' => 'Hi'])
        ->assertForbidden();
});

it('refuses a guest message without a started conversation', function () {
    $this->postJson(route('chat.messages.store'), ['body' => 'Hi'])->assertForbidden();

    expect(ChatConversation::count())->toBe(0);
});

it('continues the existing conversation when a guest with a cookie starts again', function () {
    $conversation = ChatConversation::factory()->guest('guest-token')->create();

    $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, 'guest-token')
        ->postJson(route('chat.guest.start'), startGuestChat())
        ->assertCreated();

    expect(ChatConversation::count())->toBe(1)
        ->and($conversation->messages()->count())->toBe(1);
});

it('refuses a guest start without a valid email', function (array $fields) {
    $this->postJson(route('chat.guest.start'), startGuestChat($fields))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    expect(ChatConversation::count())->toBe(0);
})->with([
    'missing' => [['email' => '']],
    'not an email' => [['email' => 'not-an-email']],
]);

it('refuses a guest start when the honeypot is filled', function () {
    $this->postJson(route('chat.guest.start'), startGuestChat(['website' => 'https://spam.example']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('website');

    expect(ChatConversation::count())->toBe(0);
});

it('refuses a guest start from a logged-in user', function () {
    $this->actingAs(User::factory()->create())
        ->postJson(route('chat.guest.start'), startGuestChat())
        ->assertForbidden();

    expect(ChatConversation::count())->toBe(0);
});

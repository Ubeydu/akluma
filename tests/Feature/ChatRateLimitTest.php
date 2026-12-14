<?php

use App\Models\ChatConversation;
use App\Models\User;
use App\Services\GuestChatService;

/**
 * The support chat's named rate limiters (#771): chat-guest-start counts new guest
 * conversations per IP, and chat-message counts messages per sender.
 */
it('allows five new guest conversations an hour from one IP, then refuses', function () {
    foreach (range(1, 5) as $i) {
        $this->postJson(route('chat.guest.start'), ['body' => "Hi {$i}", 'email' => "guest{$i}@example.com"])
            ->assertCreated();
    }

    $this->postJson(route('chat.guest.start'), ['body' => 'Hi 6', 'email' => 'guest6@example.com'])
        ->assertTooManyRequests()
        ->assertExactJson(['message' => __('chat_too_many_new_chats')]);

    expect(ChatConversation::count())->toBe(5);
});

it('allows 20 messages a minute from one user, then refuses only that user', function () {
    $user = User::factory()->create(['language' => 'tr']);
    $other = User::factory()->create();

    foreach (range(1, 20) as $i) {
        $this->actingAs($user)->postJson(route('chat.messages.store'), ['body' => "Message {$i}"])->assertCreated();
    }

    $this->actingAs($user)
        ->postJson(route('chat.messages.store'), ['body' => 'One too many'])
        ->assertTooManyRequests()
        ->assertExactJson(['message' => trans('chat_too_many_messages', [], 'tr')]);

    $this->actingAs($other)->postJson(route('chat.messages.store'), ['body' => 'Hi'])->assertCreated();
});

it('counts guest messages per cookie, not per IP', function () {
    ChatConversation::factory()->guest('token-a')->create();
    ChatConversation::factory()->guest('token-b')->create();

    foreach (range(1, 20) as $i) {
        $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, 'token-a')
            ->postJson(route('chat.messages.store'), ['body' => "Message {$i}"])
            ->assertCreated();
    }

    $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, 'token-a')
        ->postJson(route('chat.messages.store'), ['body' => 'One too many'])
        ->assertTooManyRequests();

    $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, 'token-b')
        ->postJson(route('chat.messages.store'), ['body' => 'Hi'])
        ->assertCreated();
});

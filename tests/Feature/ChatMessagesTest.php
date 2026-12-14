<?php

use App\Enums\ChatSender;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;

/**
 * The user side of the support chat (#771): reading the conversation and sending messages.
 */
it('shows a user with no conversation an empty chat', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson(route('chat.messages.index'))
        ->assertOk()
        ->assertExactJson(['started' => false, 'messages' => [], 'founder_online_until' => null]);

    expect(ChatConversation::count())->toBe(0);
});

it('creates the conversation with the first message', function () {
    $user = User::factory()->create(['language' => 'fr']);

    $this->actingAs($user)
        ->postJson(route('chat.messages.store'), ['body' => 'Bonjour', 'page' => '/fr/mes-tirelires/12'])
        ->assertCreated()
        ->assertJsonPath('data.sender', 'user')
        ->assertJsonPath('data.body', 'Bonjour');

    $conversation = $user->chatConversation;
    $message = $conversation->messages->sole();

    expect($conversation->locale)->toBe('fr')
        ->and($conversation->opened_from_path)->toBe('/mes-tirelires/12')
        ->and($conversation->opened_from_route)->toBe('localized.piggy-banks.show')
        ->and($conversation->last_message_at->equalTo($message->created_at))->toBeTrue()
        ->and($message->sender)->toBe(ChatSender::User);
});

it('adds later messages to the same conversation and keeps the first page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('chat.messages.store'), ['body' => 'One', 'page' => '/en/dashboard']);
    $this->actingAs($user)->postJson(route('chat.messages.store'), ['body' => 'Two', 'page' => '/en/piggy-banks']);

    expect(ChatConversation::count())->toBe(1)
        ->and($user->chatConversation->messages()->count())->toBe(2)
        ->and($user->chatConversation->opened_from_route)->toBe('localized.dashboard');
});

it('stores no page when the page does not match a route', function (?string $page, ?string $path) {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('chat.messages.store'), ['body' => 'Hi', 'page' => $page])->assertCreated();

    expect($user->chatConversation->opened_from_path)->toBe($path)
        ->and($user->chatConversation->opened_from_route)->toBeNull();
})->with([
    'no page' => [null, null],
    'site root' => ['/', '/'],
]);

it('returns only the user\'s own messages, oldest first, after a given id', function () {
    $user = User::factory()->create();
    $conversation = ChatConversation::factory()->for($user)->create();
    $first = ChatMessage::factory()->for($conversation, 'conversation')->create();
    $second = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create();
    $third = ChatMessage::factory()->for($conversation, 'conversation')->create();
    ChatMessage::factory()->create();

    $this->actingAs($user)
        ->getJson(route('chat.messages.index'))
        ->assertOk()
        ->assertJsonPath('started', true)
        ->assertJsonPath('messages.*.id', [$first->id, $second->id, $third->id])
        ->assertJsonPath('messages.1.sender', 'admin');

    $this->actingAs($user)
        ->getJson(route('chat.messages.index', ['after' => $first->id]))
        ->assertJsonPath('messages.*.id', [$second->id, $third->id]);
});

it('refuses an empty or too long message', function (string $body) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('chat.messages.store'), ['body' => $body])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('body');

    expect(ChatConversation::count())->toBe(0);
})->with([
    'empty' => [''],
    'only spaces' => ['   '],
    'too long' => [str_repeat('a', 2001)],
]);

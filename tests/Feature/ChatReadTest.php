<?php

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\GuestChatService;
use Illuminate\Support\Carbon;

/**
 * Marking the founder's messages as read from the chat panel (#771).
 */
it('marks the founder messages up to the given id as read, and nothing else', function () {
    $user = User::factory()->create();
    $conversation = ChatConversation::factory()->for($user)->create();
    $own = ChatMessage::factory()->for($conversation, 'conversation')->create();
    $seen = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create();
    $later = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create();
    $elsewhere = ChatMessage::factory()->fromAdmin()->create();

    $this->actingAs($user)
        ->postJson(route('chat.read'), ['up_to' => $seen->id])
        ->assertNoContent();

    expect($seen->fresh()->read_at)->not->toBeNull()
        ->and($own->fresh()->read_at)->toBeNull()
        ->and($later->fresh()->read_at)->toBeNull()
        ->and($elsewhere->fresh()->read_at)->toBeNull()
        ->and($conversation->fresh()->user_last_read_at)->not->toBeNull();
});

it('keeps the first read time of a message already read', function () {
    $user = User::factory()->create();
    $conversation = ChatConversation::factory()->for($user)->create();
    $firstRead = Carbon::parse('2026-10-01 09:00:00');
    $message = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create(['read_at' => $firstRead]);

    $this->actingAs($user)->postJson(route('chat.read'), ['up_to' => $message->id])->assertNoContent();

    expect($message->fresh()->read_at->equalTo($firstRead))->toBeTrue();
});

it('marks a guest\'s messages as read through the cookie', function () {
    $conversation = ChatConversation::factory()->guest('guest-token')->create();
    $message = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create();

    $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, 'guest-token')
        ->postJson(route('chat.read'), ['up_to' => $message->id])
        ->assertNoContent();

    expect($message->fresh()->read_at)->not->toBeNull();
});

it('does nothing for someone without a conversation', function () {
    $message = ChatMessage::factory()->fromAdmin()->create();

    $this->postJson(route('chat.read'), ['up_to' => $message->id])->assertNoContent();

    expect($message->fresh()->read_at)->toBeNull();
});

it('refuses a missing or invalid id', function (mixed $upTo) {
    $this->actingAs(User::factory()->create())
        ->postJson(route('chat.read'), ['up_to' => $upTo])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('up_to');
})->with([
    'missing' => [null],
    'zero' => [0],
    'text' => ['latest'],
]);

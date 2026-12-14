<?php

use App\Enums\ChatSender;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The support chat tables (#771): one conversation per user, and deleting an account removes
 * the user's conversation and messages through the database cascades, on both deletion paths.
 */
function giveChat(User $user): ChatConversation
{
    $conversation = ChatConversation::factory()->for($user)->create();
    ChatMessage::factory()->for($conversation, 'conversation')->create();
    ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create();

    return $conversation;
}

it('links a user to their one conversation', function () {
    $user = User::factory()->create();
    $conversation = giveChat($user);

    expect($user->chatConversation->is($conversation))->toBeTrue()
        ->and($conversation->isGuest())->toBeFalse()
        ->and($conversation->messages)->toHaveCount(2)
        ->and($conversation->messages->last()->isFromAdmin())->toBeTrue();
});

it('stores the sender as its string value and reads it back as the enum', function () {
    $message = ChatMessage::factory()->fromAdmin()->create();

    expect($message->fresh()->sender)->toBe(ChatSender::Admin)
        ->and(DB::table('chat_messages')->where('id', $message->id)->value('sender'))->toBe('admin');
});

it('refuses a sender that is not a ChatSender case', function () {
    ChatMessage::factory()->create(['sender' => 'robot']);
})->throws(ValueError::class);

it('refuses a second conversation for the same user', function () {
    $user = User::factory()->create();
    ChatConversation::factory()->for($user)->create();

    ChatConversation::factory()->for($user)->create();
})->throws(UniqueConstraintViolationException::class);

it('stores a guest conversation without a user', function () {
    $conversation = ChatConversation::factory()->guest('secret-token')->create();

    expect($conversation->isGuest())->toBeTrue()
        ->and($conversation->guest_token_hash)->toBe(hash('sha256', 'secret-token'));
});

it('removes the chat when users delete their own account', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $conversation = giveChat($user);
    $otherConversation = giveChat($other);

    $this->actingAs($user)
        ->delete('/en/profile', ['password' => 'password'])
        ->assertSessionHasNoErrors();

    expect(ChatConversation::find($conversation->id))->toBeNull()
        ->and(ChatMessage::where('chat_conversation_id', $conversation->id)->count())->toBe(0)
        ->and($otherConversation->messages()->count())->toBe(2);
});

it('removes the chat when an admin deletes a user', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $conversation = giveChat($user);

    $this->actingAs($admin)
        ->delete(route('admin.users.destroy', $user))
        ->assertRedirect(route('admin.users.index'));

    expect(ChatConversation::find($conversation->id))->toBeNull()
        ->and(ChatMessage::where('chat_conversation_id', $conversation->id)->count())->toBe(0);
});

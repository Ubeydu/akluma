<?php

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Services\GuestChatService;

/**
 * Guest chat retention (#771, plan decision 2): guest conversations are deleted 12 months
 * after their last message, with their messages; users' conversations are never pruned.
 */
it('deletes only guest conversations whose last message is over 12 months old', function () {
    $old = ChatConversation::factory()->guest()->create(['last_message_at' => now()->subMonths(12)->subDay()]);
    ChatMessage::factory()->for($old, 'conversation')->create();
    $recent = ChatConversation::factory()->guest()->create(['last_message_at' => now()->subMonths(11)]);
    $oldUser = ChatConversation::factory()->create(['last_message_at' => now()->subYears(3)]);

    $this->artisan('model:prune', ['--model' => [ChatConversation::class]])->assertSuccessful();

    expect(ChatConversation::find($old->id))->toBeNull()
        ->and(ChatMessage::where('chat_conversation_id', $old->id)->count())->toBe(0)
        ->and(ChatConversation::find($recent->id))->not->toBeNull()
        ->and(ChatConversation::find($oldUser->id))->not->toBeNull();
});

it('also deletes an old guest conversation that never got a message', function () {
    $empty = ChatConversation::factory()->guest()->create(['last_message_at' => null, 'created_at' => now()->subMonths(13)]);

    $this->artisan('model:prune', ['--model' => [ChatConversation::class]])->assertSuccessful();

    expect(ChatConversation::find($empty->id))->toBeNull();
});

it('sends a pruned guest\'s email link to a fresh chat with a notice', function () {
    $conversation = ChatConversation::factory()->guest()->create(['last_message_at' => now()->subMonths(13)]);
    $url = app(GuestChatService::class)->continueUrl($conversation);

    $this->artisan('model:prune', ['--model' => [ChatConversation::class]]);

    $this->get($url)
        ->assertRedirect('/en?chat=open')
        ->assertSessionHas('info', __('chat.link_unavailable'));
});

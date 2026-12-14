<?php

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatMessageImage;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Chat pictures expire 90 days after they were sent (#771): the file and the row go, and
 * the message keeps a count so the thread shows a placeholder.
 */
beforeEach(function () {
    Storage::fake();
});

function chatPicture(ChatMessage $message, int $daysOld): ChatMessageImage
{
    $image = ChatMessageImage::factory()->for($message, 'message')->create(['created_at' => now()->subDays($daysOld)]);
    Storage::put($image->path, 'picture');

    return $image;
}

it('deletes pictures older than 90 days, the file and the row, and counts them on the message', function () {
    $message = ChatMessage::factory()->create();
    $old = chatPicture($message, 91);
    $recent = chatPicture($message, 89);

    $this->artisan('app:expire-chat-images')
        ->expectsOutput('1 chat picture(s) removed, 0 failed.')
        ->assertSuccessful();

    expect(ChatMessageImage::find($old->id))->toBeNull()
        ->and(Storage::exists($old->path))->toBeFalse()
        ->and(ChatMessageImage::find($recent->id))->not->toBeNull()
        ->and(Storage::exists($recent->path))->toBeTrue()
        ->and($message->fresh()->images_removed)->toBe(1);
});

it('logs a failure and goes on with the next picture', function () {
    $message = ChatMessage::factory()->create();
    $failing = chatPicture($message, 100);
    $next = chatPicture($message, 100);
    Storage::shouldReceive('delete')->once()->with($failing->path)->andThrow(new RuntimeException('bucket unreachable'));
    Storage::shouldReceive('delete')->once()->with($next->path)->andReturnTrue();
    Log::spy();

    $this->artisan('app:expire-chat-images')
        ->expectsOutput('1 chat picture(s) removed, 1 failed.')
        ->assertFailed();

    expect(ChatMessageImage::find($failing->id))->not->toBeNull()
        ->and(ChatMessageImage::find($next->id))->toBeNull();
    Log::shouldHaveReceived('error')->once();
});

it('tells the panel how many pictures expired', function () {
    $user = User::factory()->create();
    $message = ChatMessage::factory()->for(ChatConversation::factory()->for($user), 'conversation')->create(['images_removed' => 2]);

    $this->actingAs($user)
        ->getJson(route('chat.messages.index'))
        ->assertJsonPath('messages.0.id', $message->id)
        ->assertJsonPath('messages.0.images_removed', 2);
});

it('shows a placeholder in the inbox for each expired picture', function () {
    $conversation = ChatConversation::factory()->create();
    ChatMessage::factory()->for($conversation, 'conversation')->create(['body' => 'See the screenshots', 'images_removed' => 2]);

    $response = $this->actingAs(User::factory()->admin()->create())->get(route('admin.inbox.show', $conversation))->assertOk();

    expect(substr_count($response->getContent(), '>Image removed after 90 days</div>'))->toBe(2);
});

it('runs every night', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('app:expire-chat-images');
});

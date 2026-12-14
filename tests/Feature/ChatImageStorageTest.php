<?php

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatMessageImage;
use App\Models\User;
use App\Services\ImageUploadService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Where support chat pictures live and how they leave (#771): a user's under their own
 * folder, the founder's in a guest chat under chat-guests/{id}, removed by the prune, the
 * orphan sweep and account deletion.
 */
beforeEach(function () {
    Storage::fake();
});

it('keeps a user\'s chat pictures in their folder and a guest chat\'s in its own', function () {
    $user = User::factory()->create();
    $userConversation = ChatConversation::factory()->for($user)->create();
    $guestConversation = ChatConversation::factory()->guest()->create();

    expect($userConversation->imageDirectory())->toBe("users/{$user->id}/chat")
        ->and($guestConversation->imageDirectory())->toBe("chat-guests/{$guestConversation->id}");
});

it('stores a picture under any folder through the same pipeline', function () {
    $file = UploadedFile::fake()->image('screenshot.png', 800, 600);

    $path = app(ImageUploadService::class)->storeIn($file, 'chat-guests/7');

    expect($path)->toStartWith('chat-guests/7/')->toEndWith('.webp')
        ->and(Storage::exists($path))->toBeTrue();
});

it('deletes a pruned guest conversation\'s pictures with it', function () {
    $conversation = ChatConversation::factory()->guest()->create(['last_message_at' => now()->subMonths(13)]);
    $image = ChatMessageImage::factory()->for(ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin(), 'message')->create();
    Storage::put($image->path, 'picture');

    $this->artisan('model:prune', ['--model' => [ChatConversation::class]])->assertSuccessful();

    expect(Storage::allFiles($conversation->imageDirectory()))->toBe([])
        ->and(ChatMessageImage::count())->toBe(0);
});

it('sweeps the picture folders of guest chats that no longer exist', function () {
    $kept = ChatConversation::factory()->guest()->create();
    Storage::put("chat-guests/{$kept->id}/a.webp", 'picture');
    Storage::put('chat-guests/999999/b.webp', 'picture');

    $this->artisan('app:sweep-orphaned-files')
        ->expectsOutput('Deleted chat-guests/999999')
        ->assertSuccessful();

    expect(Storage::allFiles('chat-guests/999999'))->toBe([])
        ->and(Storage::allFiles("chat-guests/{$kept->id}"))->toHaveCount(1);
});

it('removes a user\'s chat pictures, rows and files, when the account is deleted', function () {
    $user = User::factory()->create();
    $conversation = ChatConversation::factory()->for($user)->create();
    $image = ChatMessageImage::factory()->for(ChatMessage::factory()->for($conversation, 'conversation'), 'message')->create();
    Storage::put($image->path, 'picture');

    $this->actingAs($user)->delete('/en/profile', ['password' => 'password'])->assertSessionHasNoErrors();

    expect(ChatMessageImage::count())->toBe(0)
        ->and(Storage::allFiles("users/{$user->id}"))->toBe([]);
});

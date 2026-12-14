<?php

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatMessageImage;
use App\Models\User;
use App\Services\GuestChatService;
use Illuminate\Support\Facades\Storage;

/**
 * A guest chat moves into the account that signs in on the same device with the same
 * email (#771): the cookie and the email must both match.
 */
beforeEach(function () {
    Storage::fake();
});

function guestChat(string $email, string $token = 'guest-token'): ChatConversation
{
    $conversation = ChatConversation::factory()->guest($token)->create(['guest_email' => $email, 'last_message_at' => now()]);
    ChatMessage::factory()->for($conversation, 'conversation')->create(['body' => 'Asked as a guest']);
    $reply = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create(['body' => 'Answered with a screenshot']);
    $image = ChatMessageImage::factory()->for($reply, 'message')->create();
    Storage::put($image->path, 'screenshot');

    return $conversation;
}

function logIn(mixed $test, User $user, string $token = 'guest-token'): void
{
    $test->withCookie(GuestChatService::COOKIE_NAME, $token)
        ->post('/en/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect();
}

it('gives the guest chat to the account when the email matches', function () {
    $guest = guestChat('camille@example.com');
    $user = User::factory()->create(['email' => 'Camille@Example.com']);

    logIn($this, $user);

    $conversation = $user->chatConversation()->first();
    $image = ChatMessageImage::sole();

    expect($conversation->id)->toBe($guest->id)
        ->and($conversation->isGuest())->toBeFalse()
        ->and($conversation->guest_email)->toBeNull()
        ->and($conversation->guest_token_hash)->toBeNull()
        ->and($conversation->messages()->count())->toBe(2)
        ->and($image->path)->toStartWith("users/{$user->id}/chat/")
        ->and(Storage::exists($image->path))->toBeTrue()
        ->and(Storage::allFiles("chat-guests/{$guest->id}"))->toBe([]);
});

it('merges the guest chat into an account that already has one', function () {
    $user = User::factory()->create(['email' => 'camille@example.com']);
    $existing = ChatConversation::factory()->for($user)->create(['last_message_at' => now()->subWeek()]);
    ChatMessage::factory()->for($existing, 'conversation')->create(['body' => 'Earlier, logged in']);
    $guest = guestChat('camille@example.com');

    logIn($this, $user);

    expect(ChatConversation::find($guest->id))->toBeNull()
        ->and($existing->messages()->count())->toBe(3)
        ->and($existing->fresh()->last_message_at->greaterThan(now()->subMinute()))->toBeTrue()
        ->and(ChatMessageImage::sole()->path)->toStartWith("users/{$user->id}/chat/");
});

it('leaves the guest chat alone when the email does not match', function () {
    $guest = guestChat('someone-else@example.com');
    $user = User::factory()->create(['email' => 'camille@example.com']);

    logIn($this, $user);

    expect($guest->fresh()->isGuest())->toBeTrue()
        ->and($user->chatConversation()->exists())->toBeFalse()
        ->and(Storage::allFiles("chat-guests/{$guest->id}"))->toHaveCount(1);
});

it('leaves the guest chat alone on a device without its cookie', function () {
    $guest = guestChat('camille@example.com');
    $user = User::factory()->create(['email' => 'camille@example.com']);

    $this->post('/en/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();

    expect($guest->fresh()->isGuest())->toBeTrue();
});

it('claims the guest chat when the guest registers with the same email', function () {
    $guest = guestChat('newcomer@example.com');

    $this->withCookie(GuestChatService::COOKIE_NAME, 'guest-token')->post('/en/register', [
        'name' => 'Newcomer',
        'email' => 'newcomer@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => true,
        'privacy' => true,
    ])->assertRedirect();

    expect($guest->fresh()->user_id)->toBe(User::where('email', 'newcomer@example.com')->value('id'));
});

it('keeps everything as it was when copying a picture fails', function () {
    $guest = guestChat('camille@example.com');
    $user = User::factory()->create(['email' => 'camille@example.com']);
    Storage::shouldReceive('copy')->andThrow(new RuntimeException('bucket unreachable'));
    Storage::shouldReceive('delete')->andReturnTrue();

    logIn($this, $user);

    expect($guest->fresh()->isGuest())->toBeTrue()
        ->and(ChatMessageImage::sole()->path)->toStartWith("chat-guests/{$guest->id}/");
});

it('removes the guest cookie once the chat is claimed', function () {
    guestChat('camille@example.com');
    $user = User::factory()->create(['email' => 'camille@example.com']);

    $response = $this->withCookie(GuestChatService::COOKIE_NAME, 'guest-token')
        ->post('/en/login', ['email' => $user->email, 'password' => 'password']);

    expect($response->getCookie(GuestChatService::COOKIE_NAME, decrypt: false)?->getExpiresTime())->toBeLessThan(time());
});

it('sends the founder from a deleted conversation back to the inbox with a note', function () {
    $conversation = ChatConversation::factory()->guest()->create();
    $id = $conversation->id;
    $conversation->delete();

    $this->actingAs(User::factory()->admin()->create())
        ->get("/admin/inbox/{$id}")
        ->assertRedirect(route('admin.inbox.index'))
        ->assertSessionHas('error', 'That conversation no longer exists.');
});

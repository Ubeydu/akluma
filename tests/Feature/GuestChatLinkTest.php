<?php

use App\Models\ChatConversation;
use App\Models\User;
use App\Services\GuestChatService;
use Illuminate\Support\Facades\DB;

/**
 * The signed link in a guest's reply email (#771): it sets the same cookie token on any
 * device, so the device the guest started on keeps working too.
 */
it('sets the guest cookie and opens the chat on the welcome page in the conversation language', function () {
    $conversation = ChatConversation::factory()->guest('guest-token')->create(['locale' => 'tr']);

    $response = $this->get(app(GuestChatService::class)->continueUrl($conversation))
        ->assertRedirect('/tr?chat=open')
        ->assertCookie(GuestChatService::COOKIE_NAME);

    expect($response->getCookie(GuestChatService::COOKIE_NAME)->getValue())->toBe('guest-token');
});

it('keeps the first device working after the link is opened elsewhere', function () {
    $conversation = ChatConversation::factory()->guest('guest-token')->create();

    $this->get(app(GuestChatService::class)->continueUrl($conversation));

    $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, 'guest-token')
        ->getJson(route('chat.messages.index'))
        ->assertJsonPath('started', true);
});

it('sends a tampered link to an open chat with a notice, without the cookie', function () {
    $conversation = ChatConversation::factory()->guest()->create();
    $other = ChatConversation::factory()->guest()->create();
    $url = app(GuestChatService::class)->continueUrl($conversation);

    $this->get(str_replace("/continue/{$conversation->id}", "/continue/{$other->id}", $url))
        ->assertRedirect('/en?chat=open')
        ->assertSessionHas('info', __('chat.link_unavailable'))
        ->assertCookieMissing(GuestChatService::COOKIE_NAME);
});

it('sends a logged-out visitor to log in when the conversation now belongs to an account', function () {
    $conversation = ChatConversation::factory()->for(User::factory()->create(['language' => 'fr']))->create();

    $this->get(app(GuestChatService::class)->continueUrl($conversation))
        ->assertRedirect('/fr/connexion')
        ->assertSessionHas('url.intended', url('/fr/tableau-de-bord?chat=open'))
        ->assertCookieMissing(GuestChatService::COOKIE_NAME);
});

it('opens the account chat at once for a logged-in visitor', function () {
    $user = User::factory()->create(['language' => 'en']);
    $conversation = ChatConversation::factory()->for($user)->create();

    $this->actingAs($user)
        ->get(app(GuestChatService::class)->continueUrl($conversation))
        ->assertRedirect('/en/dashboard?chat=open');
});

it('opens a fresh chat with a notice when the conversation is gone', function () {
    $conversation = ChatConversation::factory()->guest()->create();
    $url = app(GuestChatService::class)->continueUrl($conversation);
    $conversation->delete();

    $this->get($url)
        ->assertRedirect('/en?chat=open')
        ->assertSessionHas('info', __('chat.link_unavailable'));
});

it('never answers a chat link with an error page', function (string $path) {
    $this->get($path)->assertRedirect();
})->with(['unsigned' => '/chat/continue/1', 'unknown id' => '/chat/continue/999999?signature=nonsense']);

it('stores the guest token encrypted and never serializes it', function () {
    $this->postJson(route('chat.guest.start'), ['body' => 'Hi', 'email' => 'guest@example.com'])->assertCreated();

    $conversation = ChatConversation::sole();
    $stored = DB::table('chat_conversations')->value('guest_token');

    expect($stored)->not->toBe($conversation->guest_token)
        ->and(decrypt($stored, false))->toBe($conversation->guest_token)
        ->and(GuestChatService::hash($conversation->guest_token))->toBe($conversation->guest_token_hash)
        ->and($conversation->toArray())->not->toHaveKeys(['guest_token', 'guest_token_hash']);
});

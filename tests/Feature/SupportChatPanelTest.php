<?php

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\GuestChatService;

/**
 * The support chat panel and its header icon (#771).
 */
it('shows a logged-in user the chat icon and the closed panel', function () {
    $user = User::factory()->create(['language' => 'en']);

    $this->actingAs($user)
        ->get('/en/dashboard')
        ->assertOk()
        ->assertSee('aria-label="Chat with Akluma"', false)
        ->assertSee('x-data="supportChat(', false)
        ->assertSee('Founder of Akluma');
});

it('labels the chat in the page language', function () {
    $user = User::factory()->create(['language' => 'fr']);

    $this->actingAs($user)
        ->get('/fr/tableau-de-bord')
        ->assertOk()
        ->assertSee('aria-label="Discuter avec Akluma"', false)
        ->assertSee("Fondateur d'Akluma");
});

it('shows guests the chat icon and the panel with the email step on the welcome page', function () {
    $this->get('/en')
        ->assertOk()
        ->assertSee('aria-label="Chat with Akluma"', false)
        ->assertSee('x-data="supportChat(', false)
        ->assertSee('Your email')
        ->assertSee('So I can reply if you close this page.');
});

it('shows guests the chat icon on other public pages', function () {
    $this->get('/en/about')
        ->assertOk()
        ->assertSee('aria-label="Chat with Akluma"', false)
        ->assertSee('x-data="supportChat(', false);
});

it('opens the chat from every Get Help entry and no longer renders the help popup', function (string $url, bool $loggedIn) {
    $response = $loggedIn
        ? $this->actingAs(User::factory()->create(['language' => 'en']))->get($url)
        : $this->get($url);

    $response->assertOk()
        ->assertSee("\$dispatch('open-support-chat')", false)
        ->assertDontSee('id="helpPopup"', false)
        ->assertDontSee('help-popup.js', false)
        ->assertDontSee('getHelpBtn', false);
})->with([
    'welcome, guest' => ['/en', false],
    'dashboard, logged in' => ['/en/dashboard', true],
]);

it('shows the number of unread founder replies on the icon', function () {
    $user = User::factory()->create(['language' => 'en']);
    $conversation = ChatConversation::factory()->for($user)->create();
    ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->count(2)->create();
    ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create(['read_at' => now()]);
    ChatMessage::factory()->for($conversation, 'conversation')->create();
    ChatMessage::factory()->fromAdmin()->create();

    $this->actingAs($user)
        ->get('/en/dashboard')
        ->assertSee('unread: 2,', false)
        ->assertSee('__COUNT__ unread replies', false);
});

it('shows a guest the unread count through the cookie', function () {
    $conversation = ChatConversation::factory()->guest('guest-token')->create();
    ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create();

    $this->withCookie(GuestChatService::COOKIE_NAME, 'guest-token')
        ->get('/en')
        ->assertSee('unread: 1,', false);
});

it('shows a guest without a cookie no unread count', function () {
    ChatMessage::factory()->fromAdmin()->create();

    $this->get('/en')
        ->assertSee('unread: 0,', false);
});

it('gives the panel the conversation to listen on, and none to someone who never wrote', function () {
    $user = User::factory()->create(['language' => 'en']);
    $conversation = ChatConversation::factory()->for($user)->create();

    $this->actingAs($user)->get('/en/dashboard')
        ->assertSee('\\u0022conversationId\\u0022:'.$conversation->id.',', false);
});

it('gives a guest without a conversation nothing to listen on', function () {
    $this->get('/en')->assertSee('\\u0022conversationId\\u0022:null', false);
});

it('has the founder typing indicator in the panel, in the page language', function () {
    $this->get('/fr')->assertSee("Ubeydullah est en train d'écrire");
});

it('explains the chat in the privacy policy, in every language', function (string $locale, string $title, string $retention) {
    $this->get(localizedRoute('localized.privacy', [], $locale))
        ->assertOk()
        ->assertSee($title)
        ->assertSee($retention);
})->with([
    'en' => ['en', 'Support Chat', 'Pictures sent in the chat are deleted after 90 days.'],
    'tr' => ['tr', 'Destek Sohbeti', 'Sohbette gönderilen resimler 90 gün sonra silinir.'],
    'fr' => ['fr', "Discussion d'aide", 'Les images envoyées dans la discussion sont supprimées après 90 jours.'],
]);

it('lets the message box grow with its text, up to its height limit', function () {
    $this->actingAs(User::factory()->create())
        ->get('/en/dashboard')
        ->assertOk()
        ->assertSee('x-ref="input"', false)
        ->assertSee(":class=\"tall ? 'rounded-2xl' : 'rounded-3xl'\"", false)
        ->assertSee('max-h-32', false);
});

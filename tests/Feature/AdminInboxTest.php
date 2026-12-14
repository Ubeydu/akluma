<?php

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\PiggyBank;
use App\Models\User;

/**
 * The founder's inbox in /admin (#771): the list, a conversation, and who may see them.
 */
it('keeps the inbox to admins', function () {
    $conversation = ChatConversation::factory()->create();

    $this->get(route('admin.inbox.index'))->assertRedirect();
    $this->actingAs(User::factory()->create())->get(route('admin.inbox.index'))->assertForbidden();
    $this->actingAs(User::factory()->create())->get(route('admin.inbox.show', $conversation))->assertForbidden();
});

it('lists conversations newest first, with unread ones counted in the sidebar', function () {
    $admin = User::factory()->admin()->create();
    $older = ChatConversation::factory()->for(User::factory()->create(['name' => 'Older Person']))->create(['last_message_at' => now()->subDay()]);
    ChatMessage::factory()->for($older, 'conversation')->create(['read_at' => now()]);
    $newer = ChatConversation::factory()->guest()->create(['guest_email' => 'newer@example.com', 'last_message_at' => now()]);
    ChatMessage::factory()->for($newer, 'conversation')->create(['body' => 'Is Akluma free?']);

    $this->actingAs($admin)
        ->get(route('admin.inbox.index'))
        ->assertOk()
        ->assertSeeInOrder(['newer@example.com', 'GUEST', 'Is Akluma free?', 'Older Person'])
        ->assertSee('class="ms-auto rounded-full bg-white px-2 py-0.5 text-xs font-bold text-violet-700">1</span>', false);
});

it('marks the person\'s messages read when the founder opens the conversation', function () {
    $admin = User::factory()->admin()->create();
    $conversation = ChatConversation::factory()->create();
    $fromUser = ChatMessage::factory()->for($conversation, 'conversation')->create(['body' => 'My reminder did not arrive']);
    $fromAdmin = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create();

    $this->actingAs($admin)
        ->get(route('admin.inbox.show', $conversation))
        ->assertOk()
        ->assertSee('My reminder did not arrive');

    expect($fromUser->fresh()->read_at)->not->toBeNull()
        ->and($fromAdmin->fresh()->read_at)->toBeNull()
        ->and($conversation->fresh()->admin_last_read_at)->not->toBeNull()
        ->and(ChatConversation::unreadForAdminCount())->toBe(0);
});

it('shows who the person is and the page they opened the chat on', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => 'Camille', 'language' => 'fr', 'timezone' => 'Europe/Paris']);
    $piggyBank = PiggyBank::factory()->for($user)->create(['name' => 'Vacances']);
    $conversation = ChatConversation::factory()->for($user)->create([
        'locale' => 'fr',
        'opened_from_path' => "/mes-tirelires/{$piggyBank->id}",
        'opened_from_route' => 'localized.piggy-banks.show',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.inbox.show', $conversation))
        ->assertOk()
        ->assertSee('Writes in French')
        ->assertSee('Europe/Paris')
        ->assertSee('Piggy bank details: Vacances')
        ->assertSee(route('admin.users.show', $user), false);
});

it('never names another user\'s piggy bank as the opened page', function () {
    $admin = User::factory()->admin()->create();
    $otherPiggyBank = PiggyBank::factory()->create(['name' => 'Secret']);
    $conversation = ChatConversation::factory()->create([
        'opened_from_path' => "/piggy-banks/{$otherPiggyBank->id}",
        'opened_from_route' => 'localized.piggy-banks.show',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.inbox.show', $conversation))
        ->assertSee('Piggy bank details')
        ->assertDontSee('Secret');
});

it('shows a guest\'s email and the language of the page they wrote from', function () {
    $admin = User::factory()->admin()->create();
    $conversation = ChatConversation::factory()->guest()->create([
        'guest_email' => 'guest@example.com',
        'locale' => 'tr',
        'opened_from_path' => '/some/unknown/page',
        'opened_from_route' => null,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.inbox.show', $conversation))
        ->assertOk()
        ->assertSee('guest@example.com')
        ->assertSee('Guest, no account')
        ->assertSee('Writes in Turkish')
        ->assertSee('/some/unknown/page');
});

it('sends the founder\'s reply into the conversation', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $conversation = ChatConversation::factory()->for($user)->create(['last_message_at' => now()->subHour()]);

    $this->actingAs($admin)
        ->post(route('admin.inbox.reply', $conversation), ['body' => 'Thanks, I am looking at it.'])
        ->assertRedirect(route('admin.inbox.show', $conversation));

    $reply = $conversation->messages()->sole();

    expect($reply->isFromAdmin())->toBeTrue()
        ->and($reply->body)->toBe('Thanks, I am looking at it.')
        ->and($conversation->fresh()->last_message_at->equalTo($reply->created_at))->toBeTrue();

    $this->actingAs($user)
        ->getJson(route('chat.messages.index'))
        ->assertJsonPath('messages.0.sender', 'admin');
});

it('names the person\'s language in the reply box', function () {
    $admin = User::factory()->admin()->create();
    $conversation = ChatConversation::factory()->for(User::factory()->create(['language' => 'tr']))->create();

    $this->actingAs($admin)
        ->get(route('admin.inbox.show', $conversation))
        ->assertSee('placeholder="Reply in Turkish"', false);
});

it('refuses an empty reply and keeps replies to admins', function () {
    $conversation = ChatConversation::factory()->create();

    $this->actingAs(User::factory()->admin()->create())
        ->post(route('admin.inbox.reply', $conversation), ['body' => ''])
        ->assertSessionHasErrors(['body' => 'Write a reply or add a picture first.']);

    $this->actingAs(User::factory()->create())
        ->post(route('admin.inbox.reply', $conversation), ['body' => 'Hi'])
        ->assertForbidden();

    expect($conversation->messages()->count())->toBe(0);
});

it('returns the list rows on their own, with the open conversation highlighted', function () {
    $admin = User::factory()->admin()->create();
    $conversation = ChatConversation::factory()->guest()->create(['guest_email' => 'row@example.com']);

    $this->actingAs($admin)
        ->get(route('admin.inbox.list', ['active' => $conversation->id]))
        ->assertOk()
        ->assertSee('row@example.com')
        ->assertSee('aria-current="page"', false)
        ->assertDontSee('<html', false);
});

it('gives an open thread the newer messages and marks them read', function () {
    $admin = User::factory()->admin()->create();
    $conversation = ChatConversation::factory()->create();
    $seen = ChatMessage::factory()->for($conversation, 'conversation')->create(['read_at' => now()]);
    $new = ChatMessage::factory()->for($conversation, 'conversation')->create();

    $this->actingAs($admin)
        ->getJson(route('admin.inbox.messages', ['conversation' => $conversation, 'after' => $seen->id]))
        ->assertOk()
        ->assertJsonPath('messages.*.id', [$new->id])
        ->assertJsonPath('unread_conversations', 0);

    expect($new->fresh()->read_at)->not->toBeNull();
});

it('answers a reply sent from the live thread with the stored message', function () {
    $conversation = ChatConversation::factory()->create();

    $this->actingAs(User::factory()->admin()->create())
        ->postJson(route('admin.inbox.reply', $conversation), ['body' => 'Live reply'])
        ->assertCreated()
        ->assertJsonPath('data.sender', 'admin')
        ->assertJsonPath('data.body', 'Live reply');
});

it('keeps the list and the thread messages to admins', function () {
    $conversation = ChatConversation::factory()->create();

    $this->actingAs(User::factory()->create())->get(route('admin.inbox.list'))->assertForbidden();
    $this->actingAs(User::factory()->create())->getJson(route('admin.inbox.messages', $conversation))->assertForbidden();
});

it('names who is typing in the thread', function () {
    $admin = User::factory()->admin()->create();
    $userConversation = ChatConversation::factory()->for(User::factory()->create(['name' => 'Camille']))->create();
    $guestConversation = ChatConversation::factory()->guest()->create();

    $this->actingAs($admin)->get(route('admin.inbox.show', $userConversation))->assertSee('Camille is typing');
    $this->actingAs($admin)->get(route('admin.inbox.show', $guestConversation))->assertSee('Guest is typing');
});

it('marks the newest reply the person has read as Seen', function () {
    $admin = User::factory()->admin()->create();
    $conversation = ChatConversation::factory()->create();
    $older = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create(['read_at' => now()]);
    $newest = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create(['read_at' => now()]);
    ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create();

    $this->actingAs($admin)->get(route('admin.inbox.show', $conversation))
        ->assertSee('<span x-show="seenId === '.$newest->id.'" > · Seen</span>', false)
        ->assertSee('<span x-show="seenId === '.$older->id.'"  style="display: none;" > · Seen</span>', false);
});

<?php

use App\Events\ChatInboxChanged;
use App\Events\ChatMessageSent;
use App\Events\ChatMessagesRead;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\GuestChatService;
use Illuminate\Support\Facades\Event;

/**
 * Live delivery of support chat messages over Reverb (#771): every stored message is
 * broadcast on its conversation's private channel, and only the people in a conversation
 * may join that channel.
 */
function useReverbBroadcaster(string $host = '127.0.0.1', int $port = 8080): void
{
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
        'broadcasting.connections.reverb.options.host' => $host,
        'broadcasting.connections.reverb.options.port' => $port,
        'broadcasting.connections.reverb.options.scheme' => 'http',
        'broadcasting.connections.reverb.options.useTLS' => false,
    ]);

    require base_path('routes/channels.php');
}

function authorizeChannel(mixed $test, ChatConversation $conversation): mixed
{
    return $test->postJson('/broadcasting/auth', [
        'socket_id' => '1234.5678',
        'channel_name' => 'private-chat.conversation.'.$conversation->id,
    ]);
}

it('broadcasts a user\'s message on the conversation channel', function () {
    Event::fake([ChatMessageSent::class]);
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('chat.messages.store'), ['body' => 'Hi'])->assertCreated();

    $conversation = $user->chatConversation;
    Event::assertDispatched(ChatMessageSent::class, function (ChatMessageSent $event) use ($conversation) {
        return $event->broadcastOn()[0]->name === 'private-chat.conversation.'.$conversation->id
            && $event->broadcastAs() === 'message.sent'
            && $event->broadcastWith()['body'] === 'Hi';
    });
});

it('broadcasts the founder\'s reply', function () {
    Event::fake([ChatMessageSent::class]);
    $conversation = ChatConversation::factory()->create();

    $this->actingAs(User::factory()->admin()->create())
        ->post(route('admin.inbox.reply', $conversation), ['body' => 'Hello'])
        ->assertRedirect();

    Event::assertDispatched(ChatMessageSent::class, fn (ChatMessageSent $event) => $event->broadcastWith()['sender'] === 'admin');
});

it('still stores and answers when Reverb cannot be reached', function () {
    useReverbBroadcaster(port: 1);
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('chat.messages.store'), ['body' => 'Reverb is down'])->assertCreated();

    expect(ChatMessage::sole()->body)->toBe('Reverb is down');
});

it('lets the conversation\'s user and an admin join its channel, and no one else', function () {
    useReverbBroadcaster();
    $user = User::factory()->create();
    $conversation = ChatConversation::factory()->for($user)->create();

    $this->actingAs($user);
    authorizeChannel($this, $conversation)->assertOk()->assertJsonStructure(['auth']);

    $this->actingAs(User::factory()->admin()->create());
    authorizeChannel($this, $conversation)->assertOk();

    $this->actingAs(User::factory()->create());
    authorizeChannel($this, $conversation)->assertForbidden();
});

it('lets a guest join only the channel of the conversation their cookie belongs to', function () {
    useReverbBroadcaster();
    $own = ChatConversation::factory()->guest('token-a')->create();
    $other = ChatConversation::factory()->guest('token-b')->create();
    $user = ChatConversation::factory()->create();

    $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, 'token-a');

    authorizeChannel($this, $own)->assertOk();
    authorizeChannel($this, $other)->assertForbidden();
    authorizeChannel($this, $user)->assertForbidden();
});

it('refuses a visitor without a login or a guest cookie', function () {
    useReverbBroadcaster();
    $conversation = ChatConversation::factory()->guest()->create();

    authorizeChannel($this, $conversation)->assertForbidden();
});

it('gives the panel its conversation id, so it can join the channel', function () {
    $user = User::factory()->create();
    $conversation = ChatConversation::factory()->for($user)->create();

    $this->actingAs($user)
        ->getJson(route('chat.messages.index'))
        ->assertJsonPath('conversation_id', $conversation->id);
});

it('tells the inbox about every new message, with the unread count', function () {
    Event::fake([ChatMessageSent::class, ChatInboxChanged::class]);
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('chat.messages.store'), ['body' => 'Hi'])->assertCreated();

    Event::assertDispatched(ChatInboxChanged::class, fn (ChatInboxChanged $event) => $event->broadcastOn()[0]->name === 'private-chat.inbox'
        && $event->broadcastWith() === ['conversation_id' => $user->chatConversation->id, 'unread_conversations' => 1]);
});

it('lets only admins join the inbox channel', function () {
    useReverbBroadcaster();
    $join = fn () => $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-chat.inbox']);

    $this->actingAs(User::factory()->admin()->create());
    $join()->assertOk();

    $this->actingAs(User::factory()->create());
    $join()->assertForbidden();
});

it('tells the founder\'s thread when the person reads the replies, and only when something new was read', function () {
    Event::fake([ChatMessagesRead::class]);
    $user = User::factory()->create();
    $conversation = ChatConversation::factory()->for($user)->create();
    $reply = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create();

    $this->actingAs($user)->postJson(route('chat.read'), ['up_to' => $reply->id])->assertNoContent();
    $this->actingAs($user)->postJson(route('chat.read'), ['up_to' => $reply->id])->assertNoContent();

    Event::assertDispatchedTimes(ChatMessagesRead::class, 1);
    Event::assertDispatched(ChatMessagesRead::class, fn (ChatMessagesRead $event) => $event->broadcastOn()[0]->name === 'private-chat.conversation.'.$conversation->id
        && $event->broadcastAs() === 'messages.read'
        && $event->broadcastWith() === ['reader' => 'user', 'up_to' => $reply->id]);
});

it('tells the person\'s panel when the founder opens the conversation', function () {
    Event::fake([ChatMessagesRead::class]);
    $conversation = ChatConversation::factory()->create();
    ChatMessage::factory()->for($conversation, 'conversation')->create();
    $latest = ChatMessage::factory()->for($conversation, 'conversation')->create();
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get(route('admin.inbox.show', $conversation))->assertOk();
    $this->actingAs($admin)->get(route('admin.inbox.show', $conversation))->assertOk();

    Event::assertDispatchedTimes(ChatMessagesRead::class, 1);
    Event::assertDispatched(ChatMessagesRead::class, fn (ChatMessagesRead $event) => $event->broadcastWith() === ['reader' => 'admin', 'up_to' => $latest->id]);
});

it('turns broadcasting off instead of crashing when the Reverb key is missing', function (?string $key, string $expected) {
    $saved = [$_SERVER['BROADCAST_CONNECTION'] ?? null, $_SERVER['REVERB_APP_KEY'] ?? null];
    $_SERVER['BROADCAST_CONNECTION'] = $_ENV['BROADCAST_CONNECTION'] = 'reverb';
    $_SERVER['REVERB_APP_KEY'] = $_ENV['REVERB_APP_KEY'] = $key;

    try {
        $config = require config_path('broadcasting.php');
    } finally {
        [$_SERVER['BROADCAST_CONNECTION'], $_SERVER['REVERB_APP_KEY']] = $saved;
        [$_ENV['BROADCAST_CONNECTION'], $_ENV['REVERB_APP_KEY']] = $saved;
    }

    expect($config['default'])->toBe($expected);
})->with([
    'key missing' => [null, 'null'],
    'key empty' => ['', 'null'],
    'key set' => ['some-key', 'reverb'],
]);

it('accepts websocket connections only from the configured sites', function () {
    $_SERVER['REVERB_ALLOWED_ORIGINS'] = 'akluma.com,www.akluma.com';

    try {
        $config = require config_path('reverb.php');
    } finally {
        unset($_SERVER['REVERB_ALLOWED_ORIGINS']);
    }

    expect($config['apps']['apps'][0]['allowed_origins'])->toBe(['akluma.com', 'www.akluma.com']);
});

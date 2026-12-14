<?php

use App\Enums\ChatSender;
use App\Events\ChatMessageSent;
use App\Mail\ChatReplyMail;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatMessageImage;
use App\Models\User;
use App\Services\ChatMessageWriter;
use App\Services\GuestChatService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

/**
 * Sending pictures in the support chat (#771): users and the founder can, guests cannot,
 * up to three per message, and a failed write leaves no files behind.
 */
beforeEach(function () {
    Storage::fake();
});

function picture(string $name = 'screenshot.png'): UploadedFile
{
    return UploadedFile::fake()->image($name, 800, 600);
}

it('lets a user send pictures, with or without text', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('chat.messages.store'), ['images' => [picture(), picture('b.png')]], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.body', '')
        ->assertJsonCount(2, 'data.images');

    $image = ChatMessageImage::first();
    expect($image->path)->toStartWith("users/{$user->id}/chat/")
        ->and(Storage::exists($image->path))->toBeTrue();
});

it('lets the founder send pictures in a guest conversation, under its own folder', function () {
    $conversation = ChatConversation::factory()->guest()->create();

    $this->actingAs(User::factory()->admin()->create())
        ->post(route('admin.inbox.reply', $conversation), ['body' => 'Look here', 'images' => [picture()]], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonCount(1, 'data.images');

    expect(ChatMessageImage::sole()->path)->toStartWith("chat-guests/{$conversation->id}/");
});

it('refuses pictures from guests', function () {
    $conversation = ChatConversation::factory()->guest('guest-token')->create();

    $this->withCredentials()->withCookie(GuestChatService::COOKIE_NAME, 'guest-token')
        ->post(route('chat.messages.store'), ['body' => 'Hi', 'images' => [picture()]], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('images');

    expect(ChatMessage::count())->toBe(0)
        ->and(Storage::allFiles())->toBe([]);
});

it('refuses more than three pictures and files that are not pictures', function (array $files, string $field) {
    $this->actingAs(User::factory()->create())
        ->post(route('chat.messages.store'), ['images' => $files], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(ChatMessage::count())->toBe(0);
})->with([
    'four pictures' => [fn () => [picture(), picture(), picture(), picture()], 'images'],
    'a PDF' => [fn () => [UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')], 'images.0'],
]);

it('refuses a message with neither text nor pictures', function () {
    $this->actingAs(User::factory()->create())
        ->postJson(route('chat.messages.store'), ['body' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('body');
});

it('deletes the stored pictures when the message cannot be written', function () {
    $conversation = ChatConversation::factory()->create();
    ChatMessage::creating(fn () => throw new RuntimeException('database down'));

    expect(fn () => app(ChatMessageWriter::class)->write($conversation, ChatSender::User, 'Hi', [picture()]))
        ->toThrow(RuntimeException::class);

    expect(Storage::allFiles())->toBe([]);
});

it('sends the picture links with the live message', function () {
    Event::fake([ChatMessageSent::class]);

    $this->actingAs(User::factory()->create())
        ->post(route('chat.messages.store'), ['images' => [picture()]], ['Accept' => 'application/json'])
        ->assertCreated();

    Event::assertDispatched(ChatMessageSent::class, fn (ChatMessageSent $event) => count($event->broadcastWith()['images']) === 1);
});

it('says how many pictures came with a reply in the email, without linking them', function () {
    $conversation = ChatConversation::factory()->create();
    $reply = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create(['body' => '']);
    ChatMessageImage::factory()->count(2)->for($reply, 'message')->create();

    (new ChatReplyMail(new Collection([$reply->load('images')]), 'https://akluma.com/en/dashboard?chat=open'))
        ->locale('en')
        ->assertSeeInHtml('2 pictures in the chat')
        ->assertDontSeeInHtml('chat/', false);
});

it('shows a message\'s pictures in the inbox thread, opening in the in-page viewer', function () {
    $conversation = ChatConversation::factory()->create();
    $message = ChatMessage::factory()->for($conversation, 'conversation')->create(['body' => '']);
    ChatMessageImage::factory()->count(2)->for($message, 'message')->create();

    $response = $this->actingAs(User::factory()->admin()->create())->get(route('admin.inbox.show', $conversation))->assertOk();

    expect($response->getContent())->toContain('index: 0 })')
        ->toContain('index: 1 })')
        ->toContain('x-data="imageViewer"')
        ->not->toContain('target="_blank"');
});

it('puts the in-page viewer on every page that has the chat', function (string $url) {
    $this->get($url)->assertOk()->assertSee('x-data="imageViewer"', false);
})->with(['welcome' => '/en', 'about' => '/en/about']);

it('offers the attach button only to logged-in users', function () {
    $this->get('/en')->assertDontSee('aria-label="Add pictures"', false);

    $this->actingAs(User::factory()->create(['language' => 'en']))
        ->get('/en/dashboard')
        ->assertSee('aria-label="Add pictures"', false);
});

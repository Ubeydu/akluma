<?php

use App\Enums\ChatSender;
use App\Jobs\NotifyFounderOfChatMessageJob;
use App\Mail\ChatMessageForFounderMail;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\FounderChatNotifier;
use App\Services\FounderPresenceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/**
 * The founder's email about chat messages (#771, rule D from 2026-10-20): while the
 * founder is away, the first new message of a conversation sends one email, and the
 * conversation stays quiet until the founder reads it.
 */
beforeEach(function () {
    Mail::fake();
});

it('emails the founder about a message that arrives while they are away', function () {
    $user = User::factory()->create(['name' => 'Camille']);

    $this->actingAs($user)->postJson(route('chat.messages.store'), ['body' => 'Mon rappel est perdu'])->assertCreated();

    Mail::assertQueued(ChatMessageForFounderMail::class, function (ChatMessageForFounderMail $mail) {
        return $mail->hasTo(config('mail.admin_address'))
            && $mail->envelope()->subject === 'New chat from Camille';
    });
});

it('sends one email for several messages in a row, until the founder reads them', function () {
    $user = User::factory()->create(['name' => 'Camille']);
    $admin = User::factory()->admin()->create();

    foreach (['One', 'Two', 'Three'] as $body) {
        $this->actingAs($user)->postJson(route('chat.messages.store'), ['body' => $body])->assertCreated();
    }
    Mail::assertQueuedCount(1);

    $this->actingAs($admin)->get(route('admin.inbox.show', $user->chatConversation))->assertOk();
    $this->actingAs($user)->postJson(route('chat.messages.store'), ['body' => 'Four'])->assertCreated();

    Mail::assertQueuedCount(2);
    Mail::assertQueued(ChatMessageForFounderMail::class, fn (ChatMessageForFounderMail $mail) => $mail->envelope()->subject === 'New chat message from Camille');
});

it('sends nothing while the founder is online, and checks again after the presence window', function () {
    Queue::fake();
    Carbon::setTestNow('2026-10-21 14:00:00');
    app(FounderPresenceService::class)->markActive();

    $this->actingAs(User::factory()->create())->postJson(route('chat.messages.store'), ['body' => 'Hi'])->assertCreated();

    Mail::assertNothingQueued();
    Queue::assertPushed(NotifyFounderOfChatMessageJob::class, fn (NotifyFounderOfChatMessageJob $job) => $job->check === 1
        && $job->delay->equalTo(now()->addSeconds(NotifyFounderOfChatMessageJob::RECHECK_SECONDS)));
});

/**
 * The delayed check for a message that arrived while the founder was online (#771). Each
 * test builds the message directly and runs the job by hand, as the queue would.
 */
function founderCheckMessage(): ChatMessage
{
    $conversation = ChatConversation::factory()->for(User::factory()->create(['name' => 'Camille']))->create();

    return ChatMessage::factory()->for($conversation, 'conversation')->create(['sender' => ChatSender::User, 'body' => 'Hi']);
}

function runFounderCheck(ChatMessage $message, int $check = 1): void
{
    (new NotifyFounderOfChatMessageJob($message, $check))->handle(app(FounderPresenceService::class), app(FounderChatNotifier::class));
}

it('emails the founder once they are away and the message is still unread', function () {
    runFounderCheck(founderCheckMessage());

    Mail::assertQueued(ChatMessageForFounderMail::class, fn (ChatMessageForFounderMail $mail) => $mail->hasTo(config('mail.admin_address')));
});

it('sends nothing when the founder read the message in time', function () {
    $message = founderCheckMessage();
    $message->update(['read_at' => now()]);

    runFounderCheck($message);

    Mail::assertNothingQueued();
});

it('checks again while the founder is still online', function () {
    Queue::fake();
    app(FounderPresenceService::class)->markActive();

    runFounderCheck(founderCheckMessage(), 3);

    Mail::assertNothingQueued();
    Queue::assertPushed(NotifyFounderOfChatMessageJob::class, fn (NotifyFounderOfChatMessageJob $job) => $job->check === 4);
});

it('emails after an hour of checks even while the founder is online', function () {
    Queue::fake();
    app(FounderPresenceService::class)->markActive();

    runFounderCheck(founderCheckMessage(), NotifyFounderOfChatMessageJob::MAX_CHECKS);

    Queue::assertNothingPushed();
    Mail::assertQueuedCount(1);
});

it('leaves the check to the newest message of the person', function () {
    $older = founderCheckMessage();
    ChatMessage::factory()->for($older->conversation, 'conversation')->create(['sender' => ChatSender::User, 'body' => 'Still there?']);

    runFounderCheck($older);

    Mail::assertNothingQueued();
});

it('sends one email for several messages that arrived while the founder was online', function () {
    Queue::fake();
    Carbon::setTestNow('2026-10-21 14:00:00');
    $user = User::factory()->create(['name' => 'Camille']);
    app(FounderPresenceService::class)->markActive();

    foreach (['One', 'Two', 'Three'] as $body) {
        $this->actingAs($user)->postJson(route('chat.messages.store'), ['body' => $body])->assertCreated();
    }

    Carbon::setTestNow('2026-10-21 14:03:00');
    Queue::pushed(NotifyFounderOfChatMessageJob::class)->each(fn (NotifyFounderOfChatMessageJob $job) => runFounderCheck($job->message, $job->check));

    Mail::assertQueuedCount(1);
});

it('emails the founder about a guest\'s first message', function () {
    $this->postJson(route('chat.guest.start'), ['body' => 'Is it free?', 'email' => 'guest@example.com'])->assertCreated();

    Mail::assertQueued(ChatMessageForFounderMail::class, fn (ChatMessageForFounderMail $mail) => $mail->envelope()->subject === 'New chat from guest@example.com');
});

it('shows the message, who wrote it and a link to the conversation', function () {
    $conversation = ChatConversation::factory()->for(User::factory()->create(['name' => 'Camille', 'language' => 'fr']))->create();
    $message = ChatMessage::factory()->for($conversation, 'conversation')->create(['body' => 'Mon rappel est perdu']);

    (new ChatMessageForFounderMail($message))
        ->assertSeeInHtml('Camille wrote in the chat')
        ->assertSeeInHtml('writes in French')
        ->assertSeeInHtml('Mon rappel est perdu')
        ->assertSeeInHtml(route('admin.inbox.show', $conversation));
});

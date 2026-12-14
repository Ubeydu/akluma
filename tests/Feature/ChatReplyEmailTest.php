<?php

use App\Jobs\SendChatReplyEmailJob;
use App\Mail\ChatReplyMail;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\GuestChatService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/**
 * The founder's reply by email (#771, plan decision 12): a delayed job per reply, sending
 * one email with every unread reply unless a newer reply or a read made it unnecessary.
 */
it('schedules the email ten minutes after each reply', function () {
    Queue::fake();
    $conversation = ChatConversation::factory()->create();

    $this->actingAs(User::factory()->admin()->create())
        ->postJson(route('admin.inbox.reply', $conversation), ['body' => 'Hello'])
        ->assertCreated();

    Queue::assertPushed(SendChatReplyEmailJob::class, fn (SendChatReplyEmailJob $job) => abs($job->delay->diffInSeconds(now()->addMinutes(10))) < 2);
});

it('sends one email with all unread replies, from the job of the newest one', function () {
    Mail::fake();
    $user = User::factory()->create(['language' => 'fr']);
    $conversation = ChatConversation::factory()->for($user)->create();
    $first = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create(['body' => 'Bonjour']);
    $second = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create(['body' => 'Je regarde']);

    (new SendChatReplyEmailJob($first))->handle(app(GuestChatService::class));
    Mail::assertNothingSent();

    (new SendChatReplyEmailJob($second))->handle(app(GuestChatService::class));
    Mail::assertSent(ChatReplyMail::class, function (ChatReplyMail $mail) use ($user) {
        return $mail->hasTo($user->email)
            && $mail->locale === 'fr'
            && $mail->replies->pluck('body')->all() === ['Bonjour', 'Je regarde']
            && str_contains($mail->chatUrl, '/fr/tableau-de-bord?chat=open');
    });
});

it('sends nothing when the person already read the replies', function () {
    Mail::fake();
    $conversation = ChatConversation::factory()->create();
    $reply = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create(['read_at' => now()]);

    (new SendChatReplyEmailJob($reply))->handle(app(GuestChatService::class));

    Mail::assertNothingSent();
});

it('sends a guest the signed link, in the language of the page they wrote from', function () {
    Mail::fake();
    $conversation = ChatConversation::factory()->guest()->create(['guest_email' => 'guest@example.com', 'locale' => 'tr']);
    $reply = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create();

    (new SendChatReplyEmailJob($reply))->handle(app(GuestChatService::class));

    Mail::assertSent(ChatReplyMail::class, fn (ChatReplyMail $mail) => $mail->hasTo('guest@example.com')
        && $mail->locale === 'tr'
        && str_contains($mail->chatUrl, '/chat/continue/'.$conversation->id.'?signature='));
});

it('writes the email in the person\'s language', function () {
    $conversation = ChatConversation::factory()->create();
    $reply = ChatMessage::factory()->for($conversation, 'conversation')->fromAdmin()->create(['body' => 'Merci, je regarde.']);

    (new ChatReplyMail(new Collection([$reply]), 'https://akluma.com/fr/tableau-de-bord?chat=open'))
        ->locale('fr')
        ->assertHasSubject('Ubeydullah vous a répondu sur Akluma')
        ->assertSeeInHtml('Vous avez une réponse')
        ->assertSeeInHtml('Merci, je regarde.')
        ->assertSeeInHtml('Ouvrir la discussion');
});

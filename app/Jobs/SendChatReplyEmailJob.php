<?php

namespace App\Jobs;

use App\Enums\ChatSender;
use App\Helpers\RouteHelper;
use App\Mail\ChatReplyMail;
use App\Models\ChatMessage;
use App\Services\GuestChatService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

/**
 * Emails the founder's reply to a person who has not read it (#771, plan decision 12).
 * Each founder message dispatches this job with a 10-minute delay. When it runs, it does
 * nothing if a newer founder message exists (that message's own job will send) or if
 * the person has read everything. Otherwise it sends one email with all unread founder
 * messages, in the person's language.
 */
class SendChatReplyEmailJob implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public $backoff = 60;

    /**
     * A conversation deleted with its account, or pruned, takes its messages with it.
     */
    public $deleteWhenMissingModels = true;

    public const DELAY_MINUTES = 10;

    public function __construct(public ChatMessage $message) {}

    public function handle(GuestChatService $guestChat): void
    {
        $conversation = $this->message->conversation;
        $founderMessages = $conversation->messages()->where('sender', ChatSender::Admin);

        if ((clone $founderMessages)->where('id', '>', $this->message->id)->exists()) {
            return;
        }

        $unread = (clone $founderMessages)->whereNull('read_at')->with('images')->orderBy('id')->get();

        if ($unread->isEmpty()) {
            return;
        }

        $locale = $conversation->languageCode();
        $chatUrl = $conversation->isGuest()
            ? $guestChat->continueUrl($conversation)
            : RouteHelper::localizedRoute('localized.dashboard', ['chat' => 'open'], $locale);
        $recipient = $conversation->user ?? $conversation->guest_email;

        if ($recipient === null) {
            return;
        }

        Mail::to($recipient)->locale($locale)->send(new ChatReplyMail($unread, $chatUrl));
    }
}

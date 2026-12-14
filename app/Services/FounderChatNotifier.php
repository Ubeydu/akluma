<?php

namespace App\Services;

use App\Jobs\NotifyFounderOfChatMessageJob;
use App\Mail\ChatMessageForFounderMail;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * Emails the founder about chat messages that arrive while they are away (#771). While
 * the founder is online, the live inbox count is the notification. While away, the first
 * new message of a conversation sends one email, and later ones stay quiet until the
 * founder reads the conversation, so five messages in a row mean one email. A message
 * that arrives while the founder is online gets a delayed check instead, which emails
 * the same way if the founder goes away without reading it.
 */
class FounderChatNotifier
{
    /** Long enough to cover any absence; reading the conversation clears it sooner. */
    private const REMEMBER_DAYS = 30;

    public function __construct(private FounderPresenceService $presence) {}

    public function messageArrived(ChatMessage $message): void
    {
        if ($this->presence->onlineUntil() !== null) {
            NotifyFounderOfChatMessageJob::dispatch($message)
                ->delay(now()->addSeconds(NotifyFounderOfChatMessageJob::RECHECK_SECONDS));

            return;
        }

        $this->emailOnce($message);
    }

    /**
     * One email per conversation until the founder reads it.
     */
    public function emailOnce(ChatMessage $message): void
    {
        $key = $this->key($message->conversation);

        if (! Cache::add($key, true, now()->addDays(self::REMEMBER_DAYS))) {
            return;
        }

        Mail::to(config('mail.admin_address'))->queue(new ChatMessageForFounderMail($message));
    }

    /**
     * The founder read the conversation, so the next message there emails again.
     */
    public function conversationRead(ChatConversation $conversation): void
    {
        Cache::forget($this->key($conversation));
    }

    private function key(ChatConversation $conversation): string
    {
        return 'chat.founder_notified.'.$conversation->id;
    }
}

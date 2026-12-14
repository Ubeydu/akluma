<?php

namespace App\Jobs;

use App\Enums\ChatSender;
use App\Models\ChatMessage;
use App\Services\FounderChatNotifier;
use App\Services\FounderPresenceService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Emails the founder about a message that arrived while they were online and is still
 * unread once they are away (#771). FounderChatNotifier dispatches it with a delay of one
 * presence window plus one ping. When it runs, it does nothing if a newer message from the
 * person exists (that message's own job checks instead) or if the founder has read it.
 * While the founder is still online it checks again later, and after an hour of checks it
 * emails anyway, so a message left unopened for an hour is never silent and the chain
 * always ends, even on a sync queue.
 */
class NotifyFounderOfChatMessageJob implements ShouldQueue
{
    use Queueable;

    public const RECHECK_SECONDS = FounderPresenceService::WINDOW_SECONDS + 30;

    public const MAX_CHECKS = 24;

    /**
     * A conversation deleted with its account, or pruned, takes its messages with it.
     */
    public $deleteWhenMissingModels = true;

    public function __construct(public ChatMessage $message, public int $check = 1) {}

    public function handle(FounderPresenceService $presence, FounderChatNotifier $notifier): void
    {
        $newerFromPerson = $this->message->conversation->messages()
            ->where('sender', ChatSender::User)
            ->where('id', '>', $this->message->id)
            ->exists();

        if ($newerFromPerson || $this->message->fresh()?->read_at !== null) {
            return;
        }

        if ($presence->onlineUntil() !== null && $this->check < self::MAX_CHECKS) {
            self::dispatch($this->message, $this->check + 1)
                ->delay(now()->addSeconds(self::RECHECK_SECONDS));

            return;
        }

        $notifier->emailOnce($this->message);
    }
}

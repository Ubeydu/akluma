<?php

namespace App\Events;

use App\Enums\ChatSender;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * One side of a support chat read the other side's messages up to a given id (#771), so
 * the sender's thread can show "Seen". Sent only when reading marked something new.
 */
class ChatMessagesRead implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public int $conversationId,
        public ChatSender $reader,
        public int $upTo,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('chat.conversation.'.$this->conversationId)];
    }

    public function broadcastAs(): string
    {
        return 'messages.read';
    }

    /**
     * @return array{reader: string, up_to: int}
     */
    public function broadcastWith(): array
    {
        return ['reader' => $this->reader->value, 'up_to' => $this->upTo];
    }
}

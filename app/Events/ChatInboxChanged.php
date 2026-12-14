<?php

namespace App\Events;

use App\Models\ChatConversation;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Something changed in the founder's inbox (#771): a message arrived or a reply went out.
 * Every admin page listens, so the sidebar count changes at once and an open inbox list
 * reloads its rows. Broadcast during the request, like ChatMessageSent.
 */
class ChatInboxChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public int $conversationId) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('chat.inbox')];
    }

    public function broadcastAs(): string
    {
        return 'inbox.changed';
    }

    /**
     * @return array{conversation_id: int, unread_conversations: int}
     */
    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'unread_conversations' => ChatConversation::unreadForAdminCount(),
        ];
    }
}

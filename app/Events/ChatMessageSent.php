<?php

namespace App\Events;

use App\Http\Resources\ChatMessageResource;
use App\Models\ChatMessage;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A support chat message was stored (#771). It is broadcast during the request, never
 * queued: the worker machine cannot reach Reverb, which runs only on the app machine.
 * The database stays the truth; a client that misses this event fetches the message
 * after reconnecting.
 */
class ChatMessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public ChatMessage $message) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('chat.conversation.'.$this->message->chat_conversation_id)];
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    /**
     * The same shape the panel and the inbox get from the messages endpoint.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return (new ChatMessageResource($this->message))->resolve();
    }
}

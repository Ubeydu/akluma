<?php

namespace App\Services;

use App\Enums\ChatSender;
use App\Events\ChatInboxChanged;
use App\Events\ChatMessageSent;
use App\Events\ChatMessagesRead;
use App\Models\ChatConversation;
use App\Models\ChatMessage;

/**
 * Live delivery for the support chat (#771): what a page needs to connect to Reverb, and
 * the broadcasts that follow a stored message.
 */
class ChatBroadcastService
{
    /**
     * The settings Echo connects with, handed to the page at runtime because the
     * production image is built without VITE_* values. Null when broadcasting is not on
     * Reverb, as in tests, and then pages do not connect.
     *
     * @return array{key: string, host: string, port: int, scheme: string}|null
     */
    public function echoSettings(): ?array
    {
        if (config('broadcasting.default') !== 'reverb') {
            return null;
        }

        return [
            'key' => config('broadcasting.connections.reverb.key'),
            ...config('broadcasting.connections.reverb.client'),
        ];
    }

    /**
     * Tells the conversation and the inbox about a stored message. A Reverb outage never
     * fails the send: the message is already stored, the error is reported, and the other
     * side gets the message on its next load. Failing the request instead would make the
     * sender retry and store it twice.
     */
    public function announce(ChatMessage $message): void
    {
        // event() rather than broadcast(): broadcast() sends from PendingBroadcast's
        // destructor, which runs after rescue() has returned, so a failure would escape.
        rescue(fn () => event(new ChatMessageSent($message)), report: true);
        rescue(fn () => event(new ChatInboxChanged($message->chat_conversation_id)), report: true);
    }

    /**
     * Tells the other side of a conversation that $reader read its messages up to $upTo,
     * for "Seen". Like announce(), a Reverb outage never fails the request.
     */
    public function announceRead(ChatConversation $conversation, ChatSender $reader, int $upTo): void
    {
        rescue(fn () => event(new ChatMessagesRead($conversation->id, $reader, $upTo)), report: true);
    }
}

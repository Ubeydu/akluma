<?php

namespace App\Mail;

use App\Models\ChatMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the founder that someone wrote in the support chat while they were away (#771).
 * Sent to config('mail.admin_address') at most once per conversation until the founder
 * reads it; see FounderChatNotifier.
 */
class ChatMessageForFounderMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public ChatMessage $chatMessage) {}

    public function envelope(): Envelope
    {
        $conversation = $this->chatMessage->conversation;
        $isFirst = $conversation->messages()->where('id', '<', $this->chatMessage->id)->doesntExist();

        return new Envelope(
            subject: ($isFirst ? 'New chat from ' : 'New chat message from ').$conversation->displayName(),
        );
    }

    public function content(): Content
    {
        $conversation = $this->chatMessage->conversation;

        return new Content(
            markdown: 'emails.admin.chat-message',
            with: [
                'conversation' => $conversation,
                'languageName' => config('app.available_languages')[$conversation->languageCode()] ?? mb_strtoupper($conversation->languageCode()),
                'inboxUrl' => route('admin.inbox.show', $conversation),
            ],
        );
    }
}

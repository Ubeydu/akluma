<?php

namespace App\Mail;

use App\Models\ChatMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The founder's unread chat replies, for a person who left the chat (#771). Built in the
 * person's language through ->locale() by SendChatReplyEmailJob.
 */
class ChatReplyMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  Collection<int, ChatMessage>  $replies
     */
    public function __construct(public Collection $replies, public string $chatUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('chat.email_subject'),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.chat-reply',
        );
    }
}

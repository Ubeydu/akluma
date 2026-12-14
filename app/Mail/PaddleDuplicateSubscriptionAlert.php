<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the admin address that a user pays for two Premium subscriptions at once (#985),
 * so the newer one can be cancelled and refunded in the Paddle dashboard. It carries ids
 * only: no name, email or payment details.
 */
class PaddleDuplicateSubscriptionAlert extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public int $userId,
        public string $subscriptionId,
        public string $otherSubscriptionId,
        public string $transactionId,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Akluma: user '.$this->userId.' pays for two Premium subscriptions',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.admin.duplicate-subscription',
        );
    }
}

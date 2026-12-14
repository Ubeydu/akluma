<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the admin address that Akluma could not cancel a refunded subscription at Paddle
 * (#1020), so it can be cancelled by hand before Paddle charges again. It carries ids
 * only: no name, email or payment details.
 */
class PaddleCancelFailedAlert extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public int $userId,
        public string $subscriptionId,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Akluma: cancel user '.$this->userId.'\'s refunded subscription by hand',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.admin.cancel-failed',
        );
    }
}

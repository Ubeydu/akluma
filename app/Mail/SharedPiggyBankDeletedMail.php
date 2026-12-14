<?php

namespace App\Mail;

use App\Helpers\MoneyFormatHelper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells one person that the owner deleted a shared piggy bank they were in, or had money
 * in (#839), with that person's own put-in and taken-out totals, so their inbox holds the
 * record the app no longer has. PiggyBankController::destroy() queues one per person
 * after the delete commits, and picks the language with ->locale().
 *
 * It takes plain values only, never models: the piggy bank and its rows are gone when the
 * queue sends it. $left marks a person who had left the piggy bank before the delete: the
 * email does not tell them it is gone from their account, where it no longer was. It is an
 * account notice, so it does not read the reminder email switch and has no stop link.
 */
class SharedPiggyBankDeletedMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $recipientName,
        public string $ownerName,
        public string $piggyBankName,
        public float $putIn,
        public float $takenOut,
        public string $currency,
        public bool $left = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('shared_piggy_bank_deleted_email_subject', [
                'owner' => $this->ownerName,
                'name' => $this->piggyBankName,
            ], $this->locale ?? app()->getLocale()),
        );
    }

    /**
     * The amounts are formatted here, while the mail's language is the app's language, so
     * each person reads their totals the way their language writes money.
     */
    public function content(): Content
    {
        return new Content(
            markdown: 'emails.shared-piggy-bank-deleted',
            with: [
                'formattedPutIn' => MoneyFormatHelper::format($this->putIn, $this->currency),
                'formattedTakenOut' => MoneyFormatHelper::format($this->takenOut, $this->currency),
            ],
        );
    }
}

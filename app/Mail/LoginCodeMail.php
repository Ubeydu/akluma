<?php

namespace App\Mail;

use App\Services\LoginCodeService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The 6-digit sign-in code (#592), sent to a bare email address because a new user has
 * no account yet.
 *
 * Not queued: the user is waiting on the next screen for it. The sender picks the
 * language with ->locale(), which Laravel applies only while this message is built, so
 * unlike SavingReminderMail it never changes the locale of the request that sends it.
 *
 * The subject carries the code spaced as "482 913" so it reads at a glance in a phone
 * notification. The body carries it unbroken, spaced only by CSS, so one tap or
 * double-click selects all six digits for copying.
 *
 * The button opens the code screen through a signed link, for a user whose Gmail tab
 * closed when they went back to read the code. It never signs anyone in by itself.
 */
class LoginCodeMail extends Mailable
{
    public function __construct(public string $code, public string $openUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('login_code_subject', ['code' => $this->spacedCode()]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.login-code',
            with: [
                'code' => $this->code,
                'openUrl' => $this->openUrl,
                'minutes' => LoginCodeService::CODE_LIFETIME_MINUTES,
            ],
        );
    }

    private function spacedCode(): string
    {
        return substr($this->code, 0, 3).' '.substr($this->code, 3);
    }
}

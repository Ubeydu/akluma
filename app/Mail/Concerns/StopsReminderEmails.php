<?php

namespace App\Mail\Concerns;

use Illuminate\Mail\Mailables\Headers;
use Illuminate\Support\Facades\URL;

/**
 * The way out of reminder emails (#790), for every mailable that reminds a user to save.
 * The using class has a public $user.
 *
 * The footer link and the List-Unsubscribe header carry the same signed URL, with no
 * expiry, so old emails keep working. The link opens a page with one button; mail apps
 * POST to the header's URL directly (RFC 8058 one-click), which is why that route is exempt
 * from CSRF and relies on the signature.
 */
trait StopsReminderEmails
{
    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => '<'.$this->stopRemindersUrl().'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    protected function stopRemindersUrl(): string
    {
        return URL::signedRoute('reminder-emails.stop', ['user' => $this->user->id]);
    }
}

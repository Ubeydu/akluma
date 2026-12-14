<?php

namespace App\Mail;

use App\Models\ClassicReminderSend;
use App\Models\ScheduledSaving;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AdminRetryAlert extends Mailable
{
    use Queueable, SerializesModels;

    public $saving;

    public $attemptCount;

    /**
     * Create a new message instance. $saving is a scheduled saving or, since #680, a classic
     * reminder's send row; the template says which.
     */
    public function __construct(ScheduledSaving|ClassicReminderSend $saving, int $attemptCount)
    {
        $this->saving = $saving;
        $this->attemptCount = $attemptCount;
    }

    /**
     * Build the message.
     */
    public function build()
    {
        $record = $this->saving instanceof ClassicReminderSend ? 'classic reminder' : 'saving';

        return $this
            ->subject("🚨 {$this->attemptCount} failed email attempts for {$record} ID {$this->saving->id}")
            ->markdown('emails.admin.retry-alert');
    }
}

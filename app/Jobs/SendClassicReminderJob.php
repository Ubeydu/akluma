<?php

namespace App\Jobs;

use App\Mail\ClassicReminderMail;
use App\Models\ClassicReminderSend;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends one classic savings reminder (#680) and records the outcome on its send row, as
 * SendSavingReminderJob does for a scheduled saving. The send row was marked processing by
 * the command that dispatched this job.
 */
class SendClassicReminderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 3;

    /**
     * The number of seconds to wait before retrying the job.
     *
     * @var int
     */
    public $backoff = 60;

    /**
     * A deleted piggy bank takes its send rows with it (#839), so the queued reminder is dropped.
     *
     * @var bool
     */
    public $deleteWhenMissingModels = true;

    public function __construct(public ClassicReminderSend $send) {}

    /**
     * Send the email, unless the reminder stopped since it was claimed: the user was
     * suspended, or the rule was switched off or the piggy bank closed in the meantime (a
     * deposit that reaches the target does that). A stopped reminder clears its processing
     * flag and records no attempt.
     */
    public function handle(): void
    {
        $send = $this->send->fresh();
        $piggyBank = $send?->piggyBank;
        $user = $piggyBank?->user;

        if (! $send || ! $piggyBank || ! $user) {
            Log::error('Could not find the send row, piggy bank or user for a classic reminder', [
                'classic_reminder_send_id' => $this->send->id,
            ]);

            return;
        }

        if ($user->isSuspended() || $piggyBank->status !== 'active' || ! $piggyBank->classic_reminder_enabled) {
            Log::info('Skipping classic reminder: it stopped after it was claimed', [
                'classic_reminder_send_id' => $send->id,
                'piggy_bank_id' => $piggyBank->id,
            ]);

            $statuses = $send->notification_statuses ?? [];
            $statuses['email']['processing'] = false;
            $send->notification_statuses = $statuses;
            $send->save();

            return;
        }

        $userLocale = $user->language ?? config('app.locale');
        App::setLocale($userLocale);

        $mailable = new ClassicReminderMail($user, $piggyBank, $send);
        $mailable->locale($userLocale);

        Mail::to($user)->send($mailable);

        $statuses = $send->notification_statuses ?? [];
        $statuses['email']['sent'] = true;
        $statuses['email']['sent_at'] = Carbon::now()->toDateTimeString();
        $statuses['email']['processing'] = false;

        $attempts = $send->notification_attempts ?? [];
        $attempts['email'] = ($attempts['email'] ?? 0) + 1;

        $send->notification_statuses = $statuses;
        $send->notification_attempts = $attempts;
        $send->save();
    }

    /**
     * Record a failed attempt without marking the reminder sent, so
     * app:retry-failed-reminders can pick it up under its cap (#631).
     */
    public function failed(Throwable $exception): void
    {
        $send = $this->send->fresh();

        if (! $send) {
            return;
        }

        $statuses = $send->notification_statuses ?? [];
        $statuses['email']['processing'] = false;

        $attempts = $send->notification_attempts ?? [];
        $attempts['email'] = ($attempts['email'] ?? 0) + 1;

        $send->notification_statuses = $statuses;
        $send->notification_attempts = $attempts;
        $send->save();

        Log::error('Failed to send classic reminder email', [
            'classic_reminder_send_id' => $send->id,
            'piggy_bank_id' => $send->piggy_bank_id,
            'exception' => $exception->getMessage(),
            'attempt' => $attempts['email'],
        ]);
    }
}

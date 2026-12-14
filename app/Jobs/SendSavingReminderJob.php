<?php

namespace App\Jobs;

use App\Mail\SavingReminderMail;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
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

class SendSavingReminderJob implements ShouldQueue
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
     * A deleted piggy bank takes its savings with it (#839), so the queued reminder is dropped.
     *
     * @var bool
     */
    public $deleteWhenMissingModels = true;

    /**
     * The scheduled saving instance.
     *
     * @var ScheduledSaving
     */
    protected $saving;

    /**
     * The user ID (to prevent serialization issues).
     *
     * @var int
     */
    protected $userId;

    /**
     * The piggy bank ID (to prevent serialization issues).
     *
     * @var int
     */
    protected $piggyBankId;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct(ScheduledSaving $saving)
    {
        $this->saving = $saving;
        $this->userId = $saving->piggyBank->user_id;
        $this->piggyBankId = $saving->piggy_bank_id;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        // Re-fetch models to ensure we have fresh data
        $user = User::find($this->userId);
        $piggyBank = PiggyBank::find($this->piggyBankId);
        $saving = $this->saving->fresh();

        // Log::info('📬 Reminder Job started for user ID ' . $this->userId . ' and saving ID ' . $this->saving->id);

        if (! $saving || ! $user || ! $piggyBank) {
            Log::error('Could not find saving, user or piggy bank for saving reminder', [
                'saving_id' => $this->saving->id,
                'user_id' => $this->userId,
                'piggy_bank_id' => $this->piggyBankId,
            ]);

            return;
        }

        // The reminder may have stopped since the command claimed it (#634): a re-plan archives the row,
        // and a tick, a skip or a status change leaves nothing to remind. Clear the claim, record no attempt.
        $stopReason = match (true) {
            $user->isSuspended() => 'user is suspended',
            (bool) $saving->archived => 'saving was archived by a schedule recalculation',
            $saving->status !== ScheduledSaving::STATUS_PENDING => "saving is {$saving->status}",
            $piggyBank->status !== 'active' => "piggy bank is {$piggyBank->status}",
            default => null,
        };

        if ($stopReason !== null) {
            Log::info("Skipping saving reminder: {$stopReason}", [
                'user_id' => $user->id,
                'saving_id' => $saving->id,
            ]);

            $notificationStatuses = json_decode($saving->notification_statuses ?? '', true);
            if (is_array($notificationStatuses)) {
                $notificationStatuses['email']['processing'] = false;
                $saving->notification_statuses = json_encode($notificationStatuses);
                $saving->save();
            }

            return;
        }

        // Log::info('🌐 Locale Debug Start', [
        //     'saving_id' => $this->saving->id,
        //     'user_id' => $this->userId,
        //     'piggy_bank_id' => $this->piggyBankId,
        //     'expected_locale' => $user->language,
        //     'app_locale_before_set' => App::getLocale()
        // ]);
        $previousLocale = App::getLocale(); // ⬅️ still here, just moved down

        $userLocale = $user->language ?? config('app.locale');
        App::setLocale($userLocale);

        // Log::info('🌐 Locale Debug After Set', [
        //     'user_id' => $user->id,
        //     'user_locale' => $userLocale,
        //     'app_locale_after_set' => App::getLocale()
        // ]);

        // Store the locale setting in the mailable itself to ensure it persists
        $mailable = new SavingReminderMail($user, $piggyBank, $saving);
        $mailable->locale($userLocale);

        Mail::to($user)->send($mailable);

        // Update notification status after successful send
        $notificationStatuses = json_decode($saving->notification_statuses, true);
        if (! is_array($notificationStatuses)) {
            $notificationStatuses = [
                'email' => ['sent' => false, 'sent_at' => null],
                'sms' => ['sent' => false, 'sent_at' => null],
                'push' => ['sent' => false, 'sent_at' => null],
            ];
        }

        $notificationStatuses['email']['sent'] = true;
        $notificationStatuses['email']['sent_at'] = Carbon::now()->toDateTimeString();
        $notificationStatuses['email']['processing'] = false;

        // Update attempt count
        $notificationAttempts = json_decode($saving->notification_attempts, true);
        if (! is_array($notificationAttempts)) {
            $notificationAttempts = [
                'email' => 0,
                'sms' => 0,
                'push' => 0,
            ];
        }
        $notificationAttempts['email'] += 1;

        $saving->notification_statuses = json_encode($notificationStatuses);
        $saving->notification_attempts = json_encode($notificationAttempts);
        $saving->save();

        // Log::info("Successfully sent email reminder for saving", [
        //     'saving_id' => $saving->id,
        //     'user_id' => $user->id,
        //     'piggy_bank_id' => $piggyBank->id
        // ]);
    }

    /**
     * Handle a job failure.
     *
     * @return void
     */
    public function failed(Throwable $exception)
    {
        $saving = $this->saving->fresh();

        $notificationStatuses = json_decode($saving->notification_statuses, true);
        if (is_array($notificationStatuses) && isset($notificationStatuses['email']['processing'])) {
            $notificationStatuses['email']['processing'] = false;
        }

        // Only update attempt count in case of failure, don't mark as sent
        $notificationAttempts = json_decode($saving->notification_attempts, true);
        if (! is_array($notificationAttempts)) {
            $notificationAttempts = [
                'email' => 0,
                'sms' => 0,
                'push' => 0,
            ];
        }
        $notificationAttempts['email'] += 1;

        $saving->notification_statuses = json_encode($notificationStatuses);
        $saving->notification_attempts = json_encode($notificationAttempts);

        $saving->save();

        Log::error('Failed to send saving reminder email', [
            'saving_id' => $saving->id,
            'user_id' => $this->userId,
            'piggy_bank_id' => $this->piggyBankId,
            'exception' => $exception->getMessage(),
            'attempt' => $notificationAttempts['email'],
        ]);
    }
}

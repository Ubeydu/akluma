<?php

namespace App\Console\Commands;

use App\Jobs\SendClassicReminderJob;
use App\Jobs\SendSavingReminderJob;
use App\Mail\AdminRetryAlert;
use App\Models\ClassicReminderSend;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class RetryFailedReminders extends Command
{
    /**
     * Failed job runs after which a reminder is given up and the admin is alerted once.
     * Each run is three Postmark tries a minute apart (`SendSavingReminderJob::$tries`).
     */
    private const MAX_EMAIL_ATTEMPTS = 3;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:retry-failed-reminders {--days=1 : Number of days to look back} {--date= : Override current date for testing}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Retry sending failed saving reminders and classic savings reminders';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Starting to retry failed saving reminders...');

        $baseDate = $this->option('date') ? Carbon::parse($this->option('date')) : Carbon::now('UTC');
        $lookBackDays = (int) $this->option('days');
        $startDate = $baseDate->copy()->subDays($lookBackDays)->startOfDay();
        // One day past the base date: a user ahead of UTC is already sent reminders
        // dated UTC tomorrow (#480). Only attempted rows are retried, so nothing early goes out.
        $endDate = $baseDate->copy()->addDay()->endOfDay();
        $this->info("Using base date: {$baseDate->toDateString()}");

        $this->info("Looking for failed reminders from: {$startDate->toDateString()} to {$endDate->toDateString()}");

        $scheduledSavings = ScheduledSaving::whereBetween('saving_date', [$startDate, $endDate])
            ->where('status', 'pending')
            ->where(function ($query) {
                $query->whereNull('archived')
                    ->orWhere('archived', false);
            })
            ->whereHas('piggyBank', function ($query) {
                $query->where('status', 'active');
            })
            ->get();

        $this->info("Found {$scheduledSavings->count()} scheduled savings to check for retry.");

        $retryCount = 0;

        foreach ($scheduledSavings as $saving) {
            if ($this->retrySaving($saving)) {
                $retryCount++;
            }

            // For future SMS implementation
            // FUTURE: Add similar logic for SMS retries here
        }

        // Classic savings reminders (#680), in the same window and under the same rules
        $classicSends = ClassicReminderSend::whereBetween('due_on', [$startDate->toDateString(), $endDate->toDateString()])
            ->whereHas('piggyBank', function ($query) {
                $query->where('status', 'active');
            })
            ->get();

        $this->info("Found {$classicSends->count()} classic reminders to check for retry.");

        foreach ($classicSends as $send) {
            if ($this->retryClassicSend($send)) {
                $retryCount++;
            }
        }

        $this->info("Completed retry process. Attempted to retry {$retryCount} reminders.");
    }

    /**
     * Re-dispatches the reminder for one saving under the same row lock and `processing`
     * flag that `SendSavingReminders::processSaving()` uses, so two schedulers or an
     * in-flight job cannot send it twice. Returns whether a retry was dispatched.
     */
    protected function retrySaving(ScheduledSaving $saving): bool
    {
        try {
            return DB::transaction(function () use ($saving) {
                $lockedSaving = ScheduledSaving::where('id', $saving->id)->lockForUpdate()->first();

                if (! $lockedSaving) {
                    return false;
                }

                $notificationStatuses = json_decode($lockedSaving->notification_statuses ?? '', true) ?: [];
                $emailSent = $notificationStatuses['email']['sent'] ?? false;
                $emailProcessing = $notificationStatuses['email']['processing'] ?? false;
                $emailAttempts = json_decode($lockedSaving->notification_attempts ?? '', true)['email'] ?? 0;

                $user = $lockedSaving->piggyBank->user;

                $skipReason = match (true) {
                    (bool) $emailSent => 'already sent',
                    (bool) $emailProcessing => 'being processed',
                    $emailAttempts === 0 => 'no previous attempts',
                    empty($user->email) => 'user has no email address',
                    $user->isSuspended() => 'user is suspended',
                    ! $this->emailRemindersEnabled($user) => 'email notifications disabled',
                    default => null,
                };

                if ($skipReason !== null) {
                    $this->info("Skipping saving #{$lockedSaving->id}: {$skipReason}");

                    return false;
                }

                if ($emailAttempts >= self::MAX_EMAIL_ATTEMPTS) {
                    $this->alertAdminOnce($lockedSaving, $notificationStatuses, $emailAttempts);

                    return false;
                }

                $notificationStatuses['email']['processing'] = true;
                $lockedSaving->notification_statuses = json_encode($notificationStatuses);
                $lockedSaving->save();

                // A failed dispatch throws out of the transaction, which rolls the flag back.
                SendSavingReminderJob::dispatch($lockedSaving);

                $this->info("Dispatched retry job for saving #{$lockedSaving->id} (attempt #".($emailAttempts + 1).')');

                return true;
            });
        } catch (Throwable $e) {
            $this->error("Failed to dispatch retry job for saving #{$saving->id}: {$e->getMessage()}");
            Log::error('Failed to dispatch retry job', [
                'saving_id' => $saving->id,
                'exception' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Re-dispatches a classic reminder (#680) under the same lock, `processing` flag, cap and
     * alert as retrySaving(). A reminder whose rule was switched off since it failed, by the
     * saver or by reaching the target, is not retried.
     */
    protected function retryClassicSend(ClassicReminderSend $send): bool
    {
        try {
            return DB::transaction(function () use ($send) {
                $locked = ClassicReminderSend::where('id', $send->id)->lockForUpdate()->first();

                if (! $locked) {
                    return false;
                }

                $notificationStatuses = $locked->notification_statuses ?? [];
                $emailSent = $notificationStatuses['email']['sent'] ?? false;
                $emailProcessing = $notificationStatuses['email']['processing'] ?? false;
                $emailAttempts = $locked->notification_attempts['email'] ?? 0;

                $piggyBank = $locked->piggyBank;
                $user = $piggyBank->user;

                $skipReason = match (true) {
                    (bool) $emailSent => 'already sent',
                    (bool) $emailProcessing => 'being processed',
                    $emailAttempts === 0 => 'no previous attempts',
                    ! $piggyBank->classic_reminder_enabled => 'reminder switched off',
                    empty($user->email) => 'user has no email address',
                    $user->isSuspended() => 'user is suspended',
                    ! $this->emailRemindersEnabled($user) => 'email notifications disabled',
                    default => null,
                };

                if ($skipReason !== null) {
                    $this->info("Skipping classic reminder #{$locked->id}: {$skipReason}");

                    return false;
                }

                if ($emailAttempts >= self::MAX_EMAIL_ATTEMPTS) {
                    $this->alertAdminOnce($locked, $notificationStatuses, $emailAttempts);

                    return false;
                }

                $notificationStatuses['email']['processing'] = true;
                $locked->notification_statuses = $notificationStatuses;
                $locked->save();

                // A failed dispatch throws out of the transaction, which rolls the flag back.
                SendClassicReminderJob::dispatch($locked);

                $this->info("Dispatched retry job for classic reminder #{$locked->id} (attempt #".($emailAttempts + 1).')');

                return true;
            });
        } catch (Throwable $e) {
            $this->error("Failed to dispatch retry job for classic reminder #{$send->id}: {$e->getMessage()}");
            Log::error('Failed to dispatch classic reminder retry job', [
                'classic_reminder_send_id' => $send->id,
                'exception' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Sends the admin alert for a saving that has used up its retries, once. The marker is
     * written only after the alert goes out, because the alert travels over the same mail
     * transport whose failure it reports: if that send fails, the next run tries again.
     *
     * It serves both kinds of reminder (#680). A scheduled saving stores its statuses as a
     * JSON string; a classic send row casts them to an array.
     *
     * @param  array<string, mixed>  $notificationStatuses
     */
    protected function alertAdminOnce(ScheduledSaving|ClassicReminderSend $saving, array $notificationStatuses, int $emailAttempts): void
    {
        $label = $saving instanceof ScheduledSaving ? "saving #{$saving->id}" : "classic reminder #{$saving->id}";

        if (! empty($notificationStatuses['email']['alerted_at'])) {
            $this->info("Skipping {$label}: gave up after {$emailAttempts} attempts, admin already alerted");

            return;
        }

        Log::alert(ucfirst($label)." has {$emailAttempts} failed email attempts and was not sent. Retries stopped.");

        try {
            Mail::to(config('mail.admin_address'))->send(new AdminRetryAlert($saving, $emailAttempts));
        } catch (Throwable $e) {
            $this->error("Failed to send admin alert for {$label}: {$e->getMessage()}");
            Log::error('Failed to send admin retry alert', [
                ($saving instanceof ScheduledSaving ? 'saving_id' : 'classic_reminder_send_id') => $saving->id,
                'exception' => $e->getMessage(),
            ]);

            return;
        }

        $notificationStatuses['email']['alerted_at'] = Carbon::now()->toDateTimeString();
        $saving->notification_statuses = $saving instanceof ScheduledSaving ? json_encode($notificationStatuses) : $notificationStatuses;
        $saving->save();

        $this->info(ucfirst($label)." gave up after {$emailAttempts} attempts; admin alerted");
    }

    /**
     * Whether the user has email reminders on. `notification_preferences` is cast to an
     * array but can hold a JSON string, as `SendSavingReminders::getNotificationPreferences()`
     * also allows for.
     */
    protected function emailRemindersEnabled(User $user): bool
    {
        $preferences = $user->notification_preferences;

        if (is_string($preferences)) {
            $preferences = json_decode($preferences, true);
        }

        return (bool) ($preferences['email']['enabled'] ?? false);
    }
}

<?php

namespace App\Console\Commands;

use App\Helpers\TimezoneHelper;
use App\Jobs\SendClassicReminderJob;
use App\Jobs\SendSavingReminderJob;
use App\Mail\ClassicReminderPausedMail;
use App\Models\ClassicReminderSend;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Services\ClassicReminderService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendSavingReminders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    //    protected $signature = 'app:send-saving-reminders {--force : Send reminders regardless of time}';

    protected $signature = 'app:send-saving-reminders {--force : Send reminders regardless of time} {--date= : Override date for testing}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send email reminders for scheduled savings and classic savings reminders due today';

    protected int $savingDispatchCounter = 0;

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $this->info('Starting to process saving reminders...');

        //        // Get today's date in UTC
        //        $today = Carbon::now()->toDateString();

        // An override date applies to everyone. Otherwise each user's own local date
        // decides, and every offset from UTC-12 to UTC+14 has its local date inside
        // UTC yesterday to UTC tomorrow (#480).
        if ($this->option('date')) {
            $from = $until = Carbon::parse($this->option('date'))->toDateString();
            $this->info("Processing reminders for date: {$from}");
        } else {
            $utcToday = Carbon::now('UTC');
            $from = $utcToday->copy()->subDay()->toDateString();
            $until = $utcToday->copy()->addDay()->toDateString();
            $this->info("Processing reminders due on each user's local date, between {$from} and {$until}");
        }

        // Find pending scheduled savings in the window
        $scheduledSavings = ScheduledSaving::whereDate('saving_date', '>=', $from)
            ->whereDate('saving_date', '<=', $until)
            ->where('status', 'pending')
            ->where(function ($query) {
                $query->whereNull('archived')
                    ->orWhere('archived', false);
            })
            ->whereHas('piggyBank', function ($query) {
                $query->where('status', 'active');
            })
            ->with(['piggyBank', 'piggyBank.user'])
            ->get();

        $this->info("Found {$scheduledSavings->count()} scheduled savings in the window.");

        // Group by user timezone
        $savingsByTimezone = $scheduledSavings->groupBy(function ($saving) {
            // Grouped on the stored value, not the canonical one. processTimezoneGroup()
            // is the single place that resolves a timezone, so that the fallback and its
            // warning live together. Two groups that resolve to the same zone are
            // harmless: their savings are disjoint, so nothing is dispatched twice.
            return $saving->piggyBank->user->timezone ?? 'UTC';
        });

        foreach ($savingsByTimezone as $timezone => $timezoneGroup) {
            // Log::info("🕐 Timezone group {$timezone} contains saving IDs: ".$timezoneGroup->pluck('id')->implode(', '));
        }

        foreach ($savingsByTimezone as $timezone => $timezoneGroup) {
            $this->processTimezoneGroup($timezone, $timezoneGroup);
        }

        // Classic piggy banks with a savings reminder (#680). Runs on every pass, so a day
        // with no scheduled savings still sends them.
        $this->processClassicReminders();

        $this->info('Reminder processing completed.');
        // Log::info("🧮 Total processSaving() calls in this run: {$this->savingDispatchCounter}");
    }

    /**
     * Process a group of savings for users in the same timezone.
     *
     * The try/catch covers only genuine processing failures, so one bad saving cannot abort
     * the remaining timezone groups.
     */
    protected function processTimezoneGroup(string $timezone, $savings): void
    {
        $resolved = $this->resolveReminderTimezone($timezone, $savings->count());

        try {
            $now = TimezoneHelper::localNow($resolved);

            // Only the savings due on this zone's own date. Neither --force nor test
            // mode bypasses this, since they are about the hour, not the day.
            if (! $this->option('date')) {
                $localToday = $now->toDateString();
                $savings = $savings->filter(fn ($saving) => $saving->saving_date->toDateString() === $localToday);
            }

            if (! $this->isSendingHour($now, $resolved)) {
                return;
            }

            foreach ($savings as $saving) {
                $this->processSaving($saving);
                $this->savingDispatchCounter++;
            }
        } catch (\Throwable $e) {
            $this->error("Failed processing timezone '{$resolved}': {$e->getMessage()}");
            Log::error("Failed processing saving reminders for timezone: {$resolved}", [
                'exception' => $e->getMessage(),
                'savings_count' => $savings->count(),
            ]);
            // Don't reprocess to avoid duplicate job dispatch
        }
    }

    /**
     * The classic phase (#680): every active classic piggy bank with a switched-on, complete
     * rule, grouped by its owner's stored timezone and run through the same timezone
     * resolution and 9am gate as scheduled savings. A rule is due when
     * ClassicReminderService::isDueOn() says so for the zone's local today, or for the
     * --date value when given.
     */
    protected function processClassicReminders(): void
    {
        $piggyBanks = PiggyBank::query()
            ->where('type', 'classic')
            ->where('status', 'active')
            ->where('classic_reminder_enabled', true)
            ->whereNotNull('classic_reminder_amount')
            ->whereIn('classic_reminder_frequency', ClassicReminderService::FREQUENCIES)
            ->with('user')
            ->get();

        $this->info("Found {$piggyBanks->count()} classic piggy banks with a savings reminder.");

        $service = app(ClassicReminderService::class);

        foreach ($piggyBanks->groupBy(fn (PiggyBank $piggyBank) => $piggyBank->user->timezone ?? 'UTC') as $timezone => $group) {
            $resolved = $this->resolveReminderTimezone($timezone, $group->count(), 'classic reminders');

            try {
                $now = TimezoneHelper::localNow($resolved);
                $dueOn = $this->option('date')
                    ? Carbon::parse($this->option('date'))->toDateString()
                    : $now->toDateString();
                $due = $group->filter(fn (PiggyBank $piggyBank) => $service->isDueOn($piggyBank, $dueOn));

                if (! $this->isSendingHour($now, $resolved)) {
                    continue;
                }

                foreach ($due as $piggyBank) {
                    $this->processClassicReminder($piggyBank, $dueOn);
                }
            } catch (\Throwable $e) {
                $this->error("Failed processing classic reminders for timezone '{$resolved}': {$e->getMessage()}");
                Log::error("Failed processing classic reminders for timezone: {$resolved}", [
                    'exception' => $e->getMessage(),
                    'piggy_banks_count' => $group->count(),
                ]);
            }
        }
    }

    /**
     * Claim and dispatch one classic reminder, under a lock on the piggy bank.
     *
     * The rule, the status and the target are read again under the lock, since a deposit
     * that reaches the target switches the rule off under the same lock. The user checks
     * come first, so a skipped reminder leaves no send row. The send row is unique on
     * (piggy_bank_id, due_on), and it is marked processing before the job is dispatched, so
     * every later pass in the 9 o'clock hour skips it (#631).
     */
    protected function processClassicReminder(PiggyBank $piggyBank, string $dueOn): void
    {
        try {
            DB::transaction(function () use ($piggyBank, $dueOn) {
                $locked = PiggyBank::where('id', $piggyBank->id)->lockForUpdate()->first();

                if (! $locked
                    || $locked->status !== 'active'
                    || ! $locked->classic_reminder_enabled
                    || $locked->hasReachedTarget()
                    || ! app(ClassicReminderService::class)->isDueOn($locked, $dueOn)) {
                    $this->info("Skipping classic piggy bank #{$piggyBank->id}: its reminder is no longer due");

                    return;
                }

                $user = $locked->user;

                if (empty($user->email)) {
                    $this->info("Skipping classic piggy bank #{$locked->id}: user has no email address");

                    return;
                }

                if ($user->isSuspended()) {
                    $this->info("Skipping classic piggy bank #{$locked->id}: user is suspended");

                    return;
                }

                $preferences = $this->getNotificationPreferences($locked);
                if (! isset($preferences['email']) || ! $preferences['email']['enabled']) {
                    $this->info("Skipping classic piggy bank #{$locked->id}: email notifications disabled");

                    return;
                }

                if (app(ClassicReminderService::class)->hasGoneQuiet($locked, $dueOn)) {
                    $locked->update(['classic_reminder_enabled' => false]);
                    $quietAfter = ClassicReminderService::QUIET_AFTER[$locked->classic_reminder_frequency];
                    $this->info("Pausing classic piggy bank #{$locked->id}: {$quietAfter} reminders with no money in or out");

                    Mail::to($user)->queue(
                        (new ClassicReminderPausedMail($user, $locked, $quietAfter))->locale($user->language ?? config('app.locale'))
                    );

                    return;
                }

                $send = ClassicReminderSend::firstOrCreate(
                    ['piggy_bank_id' => $locked->id, 'due_on' => $dueOn],
                    [
                        'amount' => $locked->classic_reminder_amount,
                        'notification_statuses' => ['email' => ['sent' => false, 'sent_at' => null]],
                        'notification_attempts' => ['email' => 0],
                    ],
                );

                $statuses = $send->notification_statuses ?? [];
                if (($statuses['email']['sent'] ?? false) || ($statuses['email']['processing'] ?? false)) {
                    $this->info("Skipping classic piggy bank #{$locked->id}: email already ".
                        (($statuses['email']['sent'] ?? false) ? 'sent' : 'being processed'));

                    return;
                }

                if (($send->notification_attempts['email'] ?? 0) > 0) {
                    $this->info("Skipping classic piggy bank #{$locked->id}: already attempted; retries are handled by app:retry-failed-reminders");

                    return;
                }

                $statuses['email']['processing'] = true;
                $send->notification_statuses = $statuses;
                $send->save();

                SendClassicReminderJob::dispatch($send);

                $this->info("Successfully dispatched classic reminder job for piggy bank #{$locked->id}");
            }, 3);
        } catch (\Exception $e) {
            Log::error("Transaction failed for classic reminder of piggy bank #{$piggyBank->id}", [
                'exception' => $e->getMessage(),
            ]);
            $this->error("Transaction failed for classic reminder of piggy bank #{$piggyBank->id}: {$e->getMessage()}");
        }
    }

    /**
     * Resolve a stored timezone for a group of reminders.
     *
     * This is the only place a stored timezone is resolved, for every kind of reminder the
     * command sends (#680), so they cannot disagree about a user's day (#480). A value that
     * resolves nowhere falls back to UTC and the group is still sent, rather than being
     * dropped. A reminder arriving at an odd local hour beats a reminder that never arrives,
     * and the previous behaviour dropped it silently, which is invisible to both the user and
     * the operator (#493).
     *
     * @param  string  $label  What the group holds, for the console and the log
     */
    protected function resolveReminderTimezone(string $timezone, int $count, string $label = 'savings'): string
    {
        $resolved = TimezoneHelper::normalize($timezone);

        if ($resolved === null) {
            $resolved = 'UTC';

            $this->warn("Unresolvable timezone '{$timezone}'. Falling back to UTC and sending anyway.");
            Log::warning("Unresolvable timezone, sending on UTC schedule: {$timezone}", [
                str_replace(' ', '_', $label).'_count' => $count,
            ]);
        }

        $this->info("Processing {$count} {$label} for timezone: {$resolved}");

        return $resolved;
    }

    /**
     * Whether reminders go out now in a zone: during its 9 o'clock hour, or at any hour with
     * --force or in test mode. Shared by every kind of reminder the command sends (#680).
     */
    protected function isSendingHour(Carbon $now, string $resolved): bool
    {
        if (! $this->option('force') && ! config('app.reminders_test_mode') && $now->hour != 9) {
            $this->info("Skipping timezone {$resolved}: current hour is {$now->hour}, not 9AM");

            return false;
        }

        return true;
    }

    //    /**
    //     * Process an individual scheduled saving
    //     */
    //    protected function processSaving(ScheduledSaving $saving): void
    //    {
    //        Log::info("🧪 Entering processSaving() for saving ID {$saving->id}");
    //
    //        $piggyBank = $saving->piggyBank;
    //        $user = $piggyBank->user;
    //
    //        // Skip if user has no email
    //        if (empty($user->email)) {
    //            $this->info("Skipping saving #{$saving->id}: user has no email address");
    //            return;
    //        }
    //
    //        // Skip if already sent
    //        $notificationStatuses = json_decode($saving->notification_statuses, true);
    //        if (!is_array($notificationStatuses)) {
    //            // Initialize with default structure if null or invalid
    //            $notificationStatuses = [
    //                'email' => ['sent' => false, 'sent_at' => null],
    //                'sms' => ['sent' => false, 'sent_at' => null],
    //                'push' => ['sent' => false, 'sent_at' => null]
    //            ];
    //            $saving->notification_statuses = json_encode($notificationStatuses);
    //            $saving->save();
    //            $this->info("Fixed missing notification_statuses for saving #{$saving->id}");
    //        } else if ($notificationStatuses['email']['sent']) {
    //            $this->info("Skipping saving #{$saving->id}: email already sent");
    //            return;
    //        }
    //
    //        // Check notification preferences
    //        $preferences = $this->getNotificationPreferences($piggyBank);
    //        if (!isset($preferences['email']) || !$preferences['email']['enabled']) {
    //            $this->info("Skipping saving #{$saving->id}: email notifications disabled");
    //            return;
    //        }
    //
    //        try {
    //            // Dispatch the job instead of directly queueing the email
    //            \App\Jobs\SendSavingReminderJob::dispatch($saving);
    //
    //            Log::info("✅ Dispatched reminder for saving ID {$saving->id} from SendSavingReminders");
    //
    //            $this->info("Successfully dispatched email job for saving #{$saving->id}");
    //
    //            // For future SMS implementation
    //            // FUTURE: If user has SMS enabled and is on paid plan, send SMS here
    //
    //        } catch (\Exception $e) {
    //            $this->error("Failed to dispatch email job for saving #{$saving->id}: {$e->getMessage()}");
    //            Log::error("Failed to dispatch saving reminder job", [
    //                'saving_id' => $saving->id,
    //                'piggy_bank_id' => $piggyBank->id,
    //                'user_id' => $user->id,
    //                'exception' => $e->getMessage()
    //            ]);
    //        }
    //    }

    protected function processSaving(ScheduledSaving $saving): void
    {
        // Log::info("🧪 Entering processSaving() for saving ID {$saving->id}");

        try {
            DB::transaction(function () use ($saving) {

                // 🔥 Lock the saving in the database
                $lockedSaving = ScheduledSaving::where('id', $saving->id)->lockForUpdate()->first();

                if (! $lockedSaving) {
                    $this->info('Saving no longer exists after lock attempt.');

                    return;
                }

                // A first saving dated the day its plan was created gets no reminder (#962).
                // Before any write, so the row is never marked as attempted or processing.
                if ($lockedSaving->skip_reminder) {
                    $this->info("Skipping saving #{$lockedSaving->id}: no reminder for a first saving dated its creation day");

                    return;
                }

                $piggyBank = $lockedSaving->piggyBank;
                $user = $piggyBank->user;

                // Skip if user has no email
                if (empty($user->email)) {
                    $this->info("Skipping saving #{$lockedSaving->id}: user has no email address");

                    return;
                }

                // Skip if user is suspended
                if ($user->isSuspended()) {
                    $this->info("Skipping saving #{$lockedSaving->id}: user is suspended");

                    return;
                }

                // Skip if already sent
                $notificationStatuses = json_decode($lockedSaving->notification_statuses, true);
                if (! is_array($notificationStatuses)) {
                    // Initialize with default structure if null or invalid
                    $notificationStatuses = [
                        'email' => ['sent' => false, 'sent_at' => null],
                        'sms' => ['sent' => false, 'sent_at' => null],
                        'push' => ['sent' => false, 'sent_at' => null],
                    ];
                    $lockedSaving->notification_statuses = json_encode($notificationStatuses);
                    $lockedSaving->save();
                    $this->info("Fixed missing notification_statuses for saving #{$lockedSaving->id}");
                } elseif ($notificationStatuses['email']['sent'] || ($notificationStatuses['email']['processing'] ?? false)) {
                    $this->info("Skipping saving #{$lockedSaving->id}: email already ".
                        ($notificationStatuses['email']['sent'] ? 'sent' : 'being processed'));

                    return;
                }

                // Skip if an earlier attempt failed: only app:retry-failed-reminders resends, under its cap (#631).
                // After the sent check, because a delivered reminder also counts one attempt.
                $notificationAttempts = json_decode($lockedSaving->notification_attempts ?? '', true);
                if (($notificationAttempts['email'] ?? 0) > 0) {
                    $this->info("Skipping saving #{$lockedSaving->id}: already attempted; retries are handled by app:retry-failed-reminders");

                    return;
                }

                // Check notification preferences
                $preferences = $this->getNotificationPreferences($piggyBank);
                if (! isset($preferences['email']) || ! $preferences['email']['enabled']) {
                    $this->info("Skipping saving #{$lockedSaving->id}: email notifications disabled");

                    return;
                }

                try {
                    // IMPORTANT: Mark as processing to prevent duplicate dispatches
                    $notificationStatuses['email']['processing'] = true;
                    $lockedSaving->notification_statuses = json_encode($notificationStatuses);
                    $lockedSaving->save();

                    // Dispatch the job
                    SendSavingReminderJob::dispatch($lockedSaving);

                    // Log::info("✅ Dispatched reminder for saving ID {$lockedSaving->id} from SendSavingReminders");
                    $this->info("Successfully dispatched email job for saving #{$lockedSaving->id}");

                } catch (\Exception $e) {
                    // Reset processing flag in case of error
                    $notificationStatuses['email']['processing'] = false;
                    $lockedSaving->notification_statuses = json_encode($notificationStatuses);
                    $lockedSaving->save();

                    $this->error("Failed to dispatch email job for saving #{$lockedSaving->id}: {$e->getMessage()}");
                    Log::error('Failed to dispatch saving reminder job', [
                        'saving_id' => $lockedSaving->id,
                        'piggy_bank_id' => $piggyBank->id,
                        'user_id' => $user->id,
                        'exception' => $e->getMessage(),
                    ]);
                }
            }, 3); // 3 retry attempts
        } catch (\Exception $e) {
            Log::error("Transaction failed for saving #{$saving->id}", [
                'exception' => $e->getMessage(),
            ]);
            $this->error("Transaction failed for saving #{$saving->id}: {$e->getMessage()}");
        }
    }

    /**
     * Get notification preferences for a piggy bank
     */
    public function getNotificationPreferences(PiggyBank $piggyBank): array
    {
        $user = $piggyBank->user; // Get the user who owns the piggy bank

        if (! $user) {
            return []; // If no user is found, return an empty array
        }

        $preferences = $user->notification_preferences; // Fetch the column

        // Ensure it's an array
        if (is_string($preferences)) {
            $preferences = json_decode($preferences, true);
        }

        // Return an empty array if it's still not valid
        return is_array($preferences) ? $preferences : [];

    }
}

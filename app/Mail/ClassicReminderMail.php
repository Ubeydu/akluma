<?php

namespace App\Mail;

use App\Helpers\CurrencyHelper;
use App\Helpers\MoneyFormatHelper;
use App\Mail\Concerns\StopsReminderEmails;
use App\Models\ClassicReminderSend;
use App\Models\PiggyBank;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The classic savings reminder email (#680). Not queued, like SavingReminderMail since #631:
 * SendClassicReminderJob is the queued part, so a refused send fails the job and is retried.
 *
 * "I already saved it" opens the classic page with ?add=<amount>, in the add-money field's
 * own format, so the page only pre-fills the field and nothing is added without the saver
 * confirming. "View piggy bank" opens the page plainly.
 */
class ClassicReminderMail extends Mailable
{
    use Queueable, SerializesModels, StopsReminderEmails;

    public function __construct(
        public User $user,
        public PiggyBank $piggyBank,
        public ClassicReminderSend $send,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('classic_reminder_email_subject', ['name' => $this->piggyBank->name]),
        );
    }

    public function content(): Content
    {
        $locale = $this->user->language ?? app()->getLocale();
        $amount = (float) $this->send->amount;
        $currency = $this->piggyBank->currency;

        $addValue = CurrencyHelper::hasDecimalPlaces($currency)
            ? number_format($amount, 2, '.', '')
            : (string) (int) $amount;

        $rhythm = $this->piggyBank->classic_reminder_frequency === 'weeks'
            ? __('classic_reminder_email_footer_weekly', [
                'weekday' => Carbon::create(2024, 1, $this->piggyBank->reminder_weekday)->locale($locale)->dayName,
            ])
            : __('classic_reminder_email_footer_monthly', ['day' => $this->piggyBank->reminder_day_of_month]);

        return new Content(
            markdown: 'emails.classic-reminder',
            with: [
                'formattedAmount' => MoneyFormatHelper::format($amount, $currency),
                'addUrl' => localizedRoute('localized.piggy-banks.show', ['piggy_id' => $this->piggyBank->id, 'add' => $addValue], $locale),
                'piggyBankUrl' => localizedRoute('localized.piggy-banks.show', ['piggy_id' => $this->piggyBank->id], $locale),
                'rhythm' => $rhythm,
                'stopRemindersUrl' => $this->stopRemindersUrl(),
            ],
        );
    }
}

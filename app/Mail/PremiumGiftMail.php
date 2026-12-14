<?php

namespace App\Mail;

use App\Enums\Feature;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells a user they were gifted Premium (#984), sent by PremiumGrantService::grantGift()
 * when asked to. The sender picks the language with ->locale().
 *
 * It carries no price, no purchase wording and no link to buying (#986, Decision 7 of
 * #41): email links open the installed Play app. The date is when the user's Premium
 * ends as a whole, so a gift set to follow a running one names the later date; null
 * means no end.
 */
class PremiumGiftMail extends Mailable
{
    public function __construct(public User $user, public ?CarbonInterface $endsAt) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->endsAt
                ? __('premium_gift_email_subject', ['date' => $this->endDate()])
                : __('premium_gift_email_subject_no_end'),
        );
    }

    public function content(): Content
    {
        $locale = $this->locale ?? app()->getLocale();

        return new Content(
            markdown: 'emails.premium-gift',
            with: [
                'user' => $this->user,
                'endDate' => $this->endsAt ? $this->endDate() : null,
                'featureLines' => $this->featureLines($locale),
                'statisticsUrl' => localizedRoute('localized.statistics', [], $locale),
            ],
        );
    }

    /**
     * One Markdown list item per premium feature, from the catalogue, so a tier move
     * changes the email by itself: a link when the feature has a page, otherwise where
     * to find it.
     *
     * @return list<string>
     */
    private function featureLines(string $locale): array
    {
        return collect(Feature::cases())
            ->filter(fn (Feature $feature): bool => $feature->isPremium())
            ->map(function (Feature $feature) use ($locale): string {
                $name = __("pricing.feature.{$feature->value}", [], $locale);
                $url = $feature->url($locale);
                $where = $feature->whereToFind($locale);

                return match (true) {
                    $url !== null => "[{$name}]({$url})",
                    $where !== null => "{$name}, {$where}",
                    default => $name,
                };
            })
            ->values()
            ->all();
    }

    /**
     * The end date in the user's timezone and language, with the year, since a gift
     * often ends in the next one.
     */
    private function endDate(): string
    {
        $locale = $this->locale ?? app()->getLocale();

        return $this->endsAt->copy()
            ->setTimezone($this->user->timezone ?? config('app.timezone'))
            ->locale($locale)
            ->translatedFormat(__('premium_date_format', [], $locale));
    }
}

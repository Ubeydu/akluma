<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * The Monday email to the admin address (#726): the overview's after-signup steps, built
 * from AdminMetricsService. Visitors and conversion stay out, because Plausible sends its
 * own weekly email.
 */
class WeeklyMetricsMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array{arrive: array, start: array, keep: array, finish: array, retention: Collection}  $overview
     */
    public function __construct(public array $overview) {}

    public function envelope(): Envelope
    {
        $week = $this->overview['arrive']['current'];

        return new Envelope(
            subject: 'Akluma weekly: '.$week['total'].' '.str('signup')->plural($week['total']).', week of '.$week['start']->format('M j'),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.admin.weekly-metrics',
        );
    }
}

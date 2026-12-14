<?php

namespace App\Console\Commands;

use App\Mail\WeeklyMetricsMail;
use App\Services\AdminMetricsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendWeeklyMetricsEmail extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:send-weekly-metrics-email';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Email the admin the weekly overview: signups, starts, keep and finish (#726)';

    public function handle(AdminMetricsService $metrics): int
    {
        Mail::to(config('mail.admin_address'))->send(new WeeklyMetricsMail([
            'arrive' => $metrics->arrive(),
            'start' => $metrics->start(),
            'keep' => $metrics->keep(),
            'finish' => $metrics->finish(),
            'retention' => $metrics->retentionByMonth(),
        ]));

        $this->info('Weekly metrics email sent to '.config('mail.admin_address'));

        return self::SUCCESS;
    }
}

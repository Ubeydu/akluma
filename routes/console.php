<?php

use App\Console\Commands\ExpireChatImages;
use App\Console\Commands\RefreshPaddleIps;
use App\Console\Commands\RetryFailedReminders;
use App\Console\Commands\SendSavingReminders;
use App\Console\Commands\SendWeeklyMetricsEmail;
use App\Console\Commands\SweepOrphanedFiles;
use App\Models\ChatConversation;
use App\Models\LoginCode;
use App\Models\PiggyBankInvite;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Artisan::command('logs:clear', function () {
    $logFile = storage_path('logs/laravel.log'); // Specify the file path

    if (file_exists($logFile)) {
        file_put_contents($logFile, ''); // Clear the file content
        $this->comment('The content of storage/logs/laravel.log has been cleared!');
    } else {
        $this->error('The file storage/logs/laravel.log does not exist.');
    }
})->describe('Clear the content of storage/logs/laravel.log');

// Scheduling
Schedule::command(SendSavingReminders::class)
    ->everyFiveMinutes()
    ->before(function () {
        // Log::info('🕒 schedule:run is executing (SendSavingReminders)');
    })
    ->appendOutputTo(storage_path('logs/scheduler.log'))
    ->description('Send saving reminders to users (every five minutes)');

Schedule::command(RetryFailedReminders::class)
    ->everyTenMinutes()
    ->before(function () {
        // Log::info('🕒 schedule:run is executing (RetryFailedReminders)');
    })
    ->appendOutputTo(storage_path('logs/scheduler.log'))
    ->description('Retry failed saving reminders (every ten minutes)');

Schedule::command(SendWeeklyMetricsEmail::class)
    ->weeklyOn(1, '06:00')
    ->appendOutputTo(storage_path('logs/scheduler.log'))
    ->description('Email the admin the weekly metrics (Mondays 06:00 UTC, 09:00 Istanbul)');

Schedule::command('model:prune', ['--model' => [LoginCode::class]])
    ->daily()
    ->appendOutputTo(storage_path('logs/scheduler.log'))
    ->description('Delete email sign-in codes older than a day');

Schedule::command('model:prune', ['--model' => [PiggyBankInvite::class]])
    ->daily()
    ->appendOutputTo(storage_path('logs/scheduler.log'))
    ->description('Delete shared piggy bank invite links once they have expired');

Schedule::command('model:prune', ['--model' => [ChatConversation::class]])
    ->daily()
    ->appendOutputTo(storage_path('logs/scheduler.log'))
    ->description('Delete guest chat conversations 12 months after their last message');

Schedule::command(ExpireChatImages::class)
    ->daily()
    ->appendOutputTo(storage_path('logs/scheduler.log'))
    ->description('Delete chat pictures 90 days after they were sent');

Schedule::command(SweepOrphanedFiles::class)
    ->daily()
    ->appendOutputTo(storage_path('logs/scheduler.log'))
    ->description('Delete the stored files of users and guest chats that no longer exist');

Schedule::command(RefreshPaddleIps::class)
    ->daily()
    ->appendOutputTo(storage_path('logs/scheduler.log'))
    ->description("Cache Paddle's webhook IP addresses for the allowlist");

<?php

use App\Jobs\SendClassicReminderJob;
use App\Jobs\SendSavingReminderJob;
use App\Mail\ClassicReminderPausedMail;
use App\Models\ClassicReminderSend;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
 * A reminder can sit in the queue while its piggy bank is deleted (#839). The delete takes
 * the saving, the send row and the piggy bank itself with it, so the queued item finds no
 * model when the worker unserializes it. The two reminder jobs are dropped without a failed
 * job and without an email. The reminder-paused email carries the piggy bank's id and name
 * and no model, because $deleteWhenMissingModels is not read from a mailable, so it is
 * still sent.
 *
 * The queue is switched to `database`, as in production: on the test default `sync` the
 * item would run at once, before the delete, and never be unserialized.
 */

beforeEach(function () {
    config(['queue.default' => 'database']);
});

function workTheQueueOnce(): void
{
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'default']);
}

function expectQueuedItemGoneWithoutFailure(): void
{
    expect(DB::table('jobs')->count())->toBe(1);

    workTheQueueOnce();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
}

it('drops a queued saving reminder whose piggy bank was deleted', function () {
    $piggyBank = PiggyBank::factory()->for(User::factory())->create();
    $saving = ScheduledSaving::factory()->for($piggyBank)->create();

    SendSavingReminderJob::dispatch($saving);
    $piggyBank->delete();

    expect(ScheduledSaving::find($saving->id))->toBeNull();

    expectQueuedItemGoneWithoutFailure();
});

it('drops a queued classic reminder whose piggy bank was deleted', function () {
    $send = ClassicReminderSend::factory()->create();

    SendClassicReminderJob::dispatch($send);
    $send->piggyBank->delete();

    expect(ClassicReminderSend::find($send->id))->toBeNull();

    expectQueuedItemGoneWithoutFailure();
});

it('still sends a queued reminder-paused email whose piggy bank was deleted, without a failed job', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->withClassicReminder()->create(['name' => 'Concert tickets']);

    Mail::to($user)->queue(new ClassicReminderPausedMail($user, $piggyBank, 4));
    $piggyBank->delete();

    expectQueuedItemGoneWithoutFailure();

    $messages = app('mailer')->getSymfonyTransport()->messages();

    expect($messages)->toHaveCount(1)
        ->and($messages->first()->getOriginalMessage()->getSubject())->toContain('Concert tickets')
        ->and($messages->first()->getOriginalMessage()->getHtmlBody())->toContain('Concert tickets');
});

it('sends a queued reminder-paused email while the piggy bank exists', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->withClassicReminder()->create();

    Mail::to($user)->queue(new ClassicReminderPausedMail($user, $piggyBank, 4));

    expectQueuedItemGoneWithoutFailure();

    expect(app('mailer')->getSymfonyTransport()->messages())->toHaveCount(1);
});

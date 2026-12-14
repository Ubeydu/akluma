<?php

use App\Models\LoginCode;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;

function makeLoginCodeCreatedAt(Carbon $createdAt): LoginCode
{
    Carbon::setTestNow($createdAt);

    $loginCode = LoginCode::create([
        'email' => 'someone@example.com',
        'code_hash' => hash_hmac('sha256', '123456', 'test-key'),
        'expires_at' => $createdAt->copy()->addMinutes(10),
    ]);

    Carbon::setTestNow();

    return $loginCode;
}

test('model:prune deletes login codes older than a day and keeps newer ones', function () {
    $now = Carbon::parse('2026-10-02 12:00:00');

    $old = makeLoginCodeCreatedAt($now->copy()->subDay()->subMinute());
    $recent = makeLoginCodeCreatedAt($now->copy()->subHours(23));

    Carbon::setTestNow($now);

    $this->artisan('model:prune', ['--model' => [LoginCode::class]])->assertSuccessful();

    expect(LoginCode::find($old->id))->toBeNull()
        ->and(LoginCode::find($recent->id))->not->toBeNull();

    Carbon::setTestNow();
});

test('login code pruning is scheduled daily', function () {
    $pruneEvents = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event) => str_contains($event->command ?? '', 'model:prune')
            && str_contains($event->command ?? '', 'LoginCode'));

    expect($pruneEvents)->toHaveCount(1)
        ->and($pruneEvents->first()->expression)->toBe('0 0 * * *');
});

test('a login code casts its dates and attempts', function () {
    $loginCode = makeLoginCodeCreatedAt(Carbon::parse('2026-10-02 12:00:00'))->fresh();

    expect($loginCode->expires_at)->toBeInstanceOf(Carbon::class)
        ->and($loginCode->consumed_at)->toBeNull()
        ->and($loginCode->attempts)->toBe(0);
});

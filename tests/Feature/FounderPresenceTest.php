<?php

use App\Events\FounderPresenceChanged;
use App\Models\User;
use App\Services\FounderPresenceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

/**
 * The founder's online status in the support chat (#771): the inbox heartbeat keeps it
 * for two minutes per ping, and panels learn it on open and live.
 */
it('keeps the founder online for two minutes after each heartbeat, and tells open panels', function () {
    Event::fake([FounderPresenceChanged::class]);
    Carbon::setTestNow('2026-10-20 12:00:00');

    $expected = Carbon::parse('2026-10-20 12:02:00');

    $response = $this->actingAs(User::factory()->admin()->create())
        ->postJson(route('admin.inbox.presence'), ['state' => 'active'])
        ->assertOk();

    expect(Carbon::parse($response->json('online_until'))->equalTo($expected))->toBeTrue()
        ->and(app(FounderPresenceService::class)->onlineUntil()->equalTo($expected))->toBeTrue();
    Event::assertDispatched(FounderPresenceChanged::class, fn (FounderPresenceChanged $event) => $event->broadcastOn()[0]->name === 'chat.founder-status'
        && Carbon::parse($event->broadcastWith()['online_until'])->equalTo($expected));

    Carbon::setTestNow('2026-10-20 12:02:01');
    expect(app(FounderPresenceService::class)->onlineUntil())->toBeNull();
});

it('stays online for 15 seconds after the tab says away, then goes away', function () {
    Event::fake([FounderPresenceChanged::class]);
    Carbon::setTestNow('2026-10-21 12:00:00');
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->postJson(route('admin.inbox.presence'), ['state' => 'active']);
    $this->actingAs($admin)->post(route('admin.inbox.presence'), ['state' => 'away'])->assertOk();

    $expected = Carbon::parse('2026-10-21 12:00:15');
    expect(app(FounderPresenceService::class)->onlineUntil()->equalTo($expected))->toBeTrue();
    Event::assertDispatched(FounderPresenceChanged::class, fn (FounderPresenceChanged $event) => $event->broadcastWith() !== ['online_until' => null]
        && Carbon::parse($event->broadcastWith()['online_until'])->equalTo($expected));

    Carbon::setTestNow('2026-10-21 12:00:16');
    expect(app(FounderPresenceService::class)->onlineUntil())->toBeNull();
});

it('keeps the founder online when the next admin page pings within the grace', function () {
    Event::fake([FounderPresenceChanged::class]);
    Carbon::setTestNow('2026-10-21 12:00:00');
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->postJson(route('admin.inbox.presence'), ['state' => 'active']);
    $this->actingAs($admin)->post(route('admin.inbox.presence'), ['state' => 'away']);
    Carbon::setTestNow('2026-10-21 12:00:03');
    $this->actingAs($admin)->postJson(route('admin.inbox.presence'), ['state' => 'active']);

    Carbon::setTestNow('2026-10-21 12:00:20');
    expect(app(FounderPresenceService::class)->onlineUntil()?->equalTo(Carbon::parse('2026-10-21 12:02:03')))->toBeTrue();
});

it('does not bring an away founder online with a late away', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->postJson(route('admin.inbox.presence'), ['state' => 'away'])
        ->assertOk()
        ->assertJson(['online_until' => null]);

    expect(app(FounderPresenceService::class)->onlineUntil())->toBeNull();
});

it('tells a panel on open whether the founder is online', function () {
    Carbon::setTestNow('2026-10-20 12:00:00');
    app(FounderPresenceService::class)->markActive();

    $onlineUntil = $this->getJson(route('chat.messages.index'))->json('founder_online_until');

    expect(Carbon::parse($onlineUntil)->equalTo(Carbon::parse('2026-10-20 12:02:00')))->toBeTrue();
});

it('keeps the heartbeat to admins and to known states', function () {
    $this->actingAs(User::factory()->create())
        ->postJson(route('admin.inbox.presence'), ['state' => 'active'])
        ->assertForbidden();

    $this->actingAs(User::factory()->admin()->create())
        ->postJson(route('admin.inbox.presence'), ['state' => 'busy'])
        ->assertUnprocessable();

    expect(app(FounderPresenceService::class)->onlineUntil())->toBeNull();
});

it('shows the away banner and the online label in the panel markup', function () {
    $this->get('/en')
        ->assertSee("I'm away right now. I'll reply as soon as I can, here and by email.")
        ->assertSee('Online now');
});

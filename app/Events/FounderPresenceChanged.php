<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Carbon;

/**
 * The founder came online, is still online, or went away (#771). Open chat panels listen
 * on a public channel, since the status is the same for everyone and says nothing about
 * any user, and show "Online now" until online_until passes.
 */
class FounderPresenceChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public ?Carbon $onlineUntil) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new Channel('chat.founder-status')];
    }

    public function broadcastAs(): string
    {
        return 'presence.changed';
    }

    /**
     * @return array{online_until: string|null}
     */
    public function broadcastWith(): array
    {
        return ['online_until' => $this->onlineUntil?->toIso8601String()];
    }
}

<?php

namespace App\Services;

use App\Events\FounderPresenceChanged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Whether the founder is online for the support chat (#771). While an admin tab is open,
 * visible and in use, it pings every 30 seconds, and each ping keeps the founder online
 * for two more minutes. Closing or hiding the tab sends "away", which leaves the founder
 * online for 15 more seconds, so moving between admin pages (each one says "away" as it
 * unloads, and the next pings within moments) does not flicker the panels. If the browser
 * dies without saying so, panels switch to away when the two minutes run out.
 */
class FounderPresenceService
{
    public const CACHE_KEY = 'chat.founder_online_until';

    public const WINDOW_SECONDS = 120;

    public const AWAY_GRACE_SECONDS = 15;

    public function onlineUntil(): ?Carbon
    {
        $until = Cache::get(self::CACHE_KEY);

        return $until !== null && Carbon::parse($until)->isFuture() ? Carbon::parse($until) : null;
    }

    public function markActive(): Carbon
    {
        $until = now()->addSeconds(self::WINDOW_SECONDS);
        Cache::put(self::CACHE_KEY, $until->toIso8601String(), $until);

        $this->announce($until);

        return $until;
    }

    /**
     * Shortens the founder's online time to the grace period, never lengthens it, and
     * returns what is left: null when the founder was not online.
     */
    public function markAway(): ?Carbon
    {
        $current = $this->onlineUntil();

        if ($current === null) {
            return null;
        }

        $until = $current->min(now()->addSeconds(self::AWAY_GRACE_SECONDS));
        Cache::put(self::CACHE_KEY, $until->toIso8601String(), $until);

        $this->announce($until);

        return $until;
    }

    /**
     * A Reverb outage must not break the inbox; panels then learn the status on open.
     */
    private function announce(?Carbon $until): void
    {
        rescue(fn () => event(new FounderPresenceChanged($until)), report: true);
    }
}

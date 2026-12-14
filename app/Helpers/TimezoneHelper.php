<?php

namespace App\Helpers;

use Carbon\Carbon;
use DateTimeZone;
use IntlTimeZone;
use Throwable;

/**
 * Canonicalises the IANA timezone identifiers browsers report.
 *
 * Browsers send whatever their operating system holds, which includes deprecated
 * aliases such as Asia/Calcutta and America/Buenos_Aires. Those are valid IANA names,
 * but whether PHP can construct them depends on the host: Ubuntu 22.04 ships the tzdb
 * "backward" links, Ubuntu 24.04 moved them into a separate tzdata-legacy package that
 * the Sail image does not install, and macOS bundles its own database again. The same
 * stored string therefore works in production and throws InvalidTimeZoneException in
 * local development, which is how four production rows came to break every authenticated
 * page in the Sail container while behaving perfectly on Fly.
 *
 * Normalising on write removes the problem for every reader rather than asking each of
 * them to guard. The target set is timezone_identifiers_list(DateTimeZone::ALL), which is
 * byte-identical (419 zones, same MD5) on macOS, in the Sail container and on Fly, so the
 * result of normalize() does not depend on where it runs. Resolution uses ext-intl, which
 * carries its own copy of the tz database and resolves aliases the host cannot.
 *
 * A rewrite never changes the clock: every identifier this maps onto another maps onto an
 * ICU-equivalent one, verified across all 115 rewritable identifiers with no offset
 * difference. Asia/Calcutta and Asia/Kolkata are the same place and the same time.
 *
 * A fallback is a different matter and is not silent. Identifiers that PHP can construct
 * but that are absent from the canonical set (CET, EST5EDT, HST, and Asia/Choibalsan,
 * which ICU offers no equivalent for) resolve to null, and callers substitute UTC. For
 * eleven of them that does move the clock, by up to ten hours. Keeping them instead would
 * mean accepting "it constructs on this host" as the test, which is the host-dependence
 * this class exists to remove: such a value would store on Fly and then throw in the Sail
 * container. The User mutator logs every fallback so the shift is visible. See #493.
 */
class TimezoneHelper
{
    /**
     * Fixed-offset identifiers that PHP constructs everywhere but that
     * timezone_identifiers_list(DateTimeZone::ALL) omits, so they need to pass through
     * untouched rather than be rewritten or rejected.
     */
    private const FIXED_OFFSET_PATTERN = '#^(GMT|Etc/(GMT([+-]\d{1,2})?|UTC|UCT|Universal|Zulu|Greenwich))$#';

    /**
     * The canonical identifier for $timezone, or null when it cannot be resolved.
     *
     * Null means the value is not a timezone this application can honour: a malformed
     * string, an empty one, or an obsolete SystemV name. Callers decide what to do with
     * that; normalizeOrUtc() is the usual answer.
     */
    public static function normalize(?string $timezone): ?string
    {
        $resolved = self::resolve($timezone);

        if ($resolved === null) {
            return null;
        }

        // The guard sits on the return value rather than on any single branch above,
        // so a hole in one branch cannot leak an unusable identifier. It caught a real
        // one: FIXED_OFFSET_PATTERN accepts two digits, but only Etc/GMT-14 through
        // Etc/GMT+12 exist, so Etc/GMT+13 passed the regex and then threw at the first
        // Carbon call, which is the bug this whole class was written to remove.
        //
        // This stays host-independent even though construction is host-sensitive in
        // general: the branches only ever return a member of the canonical set, which
        // is byte-identical everywhere, or a fixed-offset identifier, and the
        // Etc/GMT-14..+12 range is generated rather than a backward link, so it is
        // present on every host. Verified on macOS and in the Sail container.
        try {
            new DateTimeZone($resolved);
        } catch (Throwable) {
            return null;
        }

        return $resolved;
    }

    /**
     * Map $timezone onto a canonical identifier, without checking the result is usable.
     */
    private static function resolve(?string $timezone): ?string
    {
        if ($timezone === null) {
            return null;
        }

        $timezone = trim($timezone);

        if ($timezone === '') {
            return null;
        }

        $canonical = self::canonicalIdentifiers();

        if (isset($canonical[$timezone])) {
            return $timezone;
        }

        if (preg_match(self::FIXED_OFFSET_PATTERN, $timezone) === 1) {
            return $timezone;
        }

        $icuCanonical = IntlTimeZone::getCanonicalID($timezone);

        if (is_string($icuCanonical) && isset($canonical[$icuCanonical])) {
            return $icuCanonical;
        }

        return self::firstEquivalent($timezone, $canonical);
    }

    /**
     * The canonical identifier for $timezone, falling back to UTC.
     *
     * Use this at every call site that is about to hand the value to Carbon or
     * DateTimeZone, since neither tolerates an unresolvable string.
     */
    public static function normalizeOrUtc(?string $timezone): string
    {
        return self::normalize($timezone) ?? 'UTC';
    }

    /**
     * The current moment in $timezone, falling back to UTC.
     *
     * This is the one definition of a user's "now", and so of their "today". Every
     * reader that decides which day something belongs to for a user goes through it, so
     * the dashboard, skipping and the reminder emails cannot disagree about the date
     * (#480). It goes through Carbon so that Carbon::setTestNow() applies.
     */
    public static function localNow(?string $timezone): Carbon
    {
        return Carbon::now(self::normalizeOrUtc($timezone));
    }

    /**
     * Whether $timezone resolves to something this application can honour.
     */
    public static function isResolvable(?string $timezone): bool
    {
        return self::normalize($timezone) !== null;
    }

    /**
     * Every canonical zone as the Profile time zone picker shows it (#495), sorted by city
     * in the page language. A stored zone outside the canonical list (a fixed offset such
     * as Etc/GMT-3) is added, so the picker can always show what the account holds.
     *
     * @return list<array{id: string, city: string, country: string, offset: string, time: string}>
     */
    public static function pickerOptions(?string $selected = null): array
    {
        $identifiers = array_keys(self::canonicalIdentifiers());

        if ($selected !== null && ! in_array($selected, $identifiers, true) && self::isResolvable($selected)) {
            $identifiers[] = $selected;
        }

        $collator = new \Collator(app()->getLocale());
        $options = array_map(fn (string $timezone) => self::pickerOption($timezone), $identifiers);
        usort($options, fn (array $a, array $b) => $collator->compare($a['city'], $b['city']));

        return $options;
    }

    /**
     * Every alias a browser may report, mapped to the canonical zone the picker lists:
     * Asia/Calcutta to Asia/Kolkata, Europe/Kiev to Europe/Kyiv (#495). Browsers report ICU
     * names, and PHP's own backward-compatible list misses most of these, so the source is
     * ICU's enumeration resolved through normalize().
     *
     * @return array<string, string>
     */
    public static function aliasMap(): array
    {
        static $aliases = null;

        if ($aliases !== null) {
            return $aliases;
        }

        $canonical = self::canonicalIdentifiers();
        $aliases = [];

        foreach (IntlTimeZone::createEnumeration() as $timezone) {
            if (isset($canonical[$timezone])) {
                continue;
            }

            $normalized = self::normalize($timezone);

            if ($normalized !== null && $normalized !== $timezone && isset($canonical[$normalized])) {
                $aliases[$timezone] = $normalized;
            }
        }

        return $aliases;
    }

    /**
     * One zone as the picker shows it: Istanbul, Türkiye, GMT+3, 13:05. The country is
     * named in the page language and is empty for a zone with no country (UTC).
     *
     * @return array{id: string, city: string, country: string, offset: string, time: string}
     */
    public static function pickerOption(string $timezone): array
    {
        $now = Carbon::now($timezone);
        $region = IntlTimeZone::getRegion($timezone);
        $offset = self::offsetLabel($now);

        return [
            'id' => $timezone,
            'city' => str_starts_with($timezone, 'Etc/') ? $offset : str_replace('_', ' ', substr(strrchr('/'.$timezone, '/'), 1)),
            'country' => is_string($region) && strlen($region) === 2 ? \Locale::getDisplayRegion('-'.$region, app()->getLocale()) : '',
            'offset' => $offset,
            'time' => $now->format('H:i'),
        ];
    }

    /**
     * The offset of $moment from GMT as people write it: GMT, GMT+3, GMT+5:30, GMT-3:30.
     */
    private static function offsetLabel(Carbon $moment): string
    {
        $seconds = $moment->getOffset();

        if ($seconds === 0) {
            return 'GMT';
        }

        $hours = intdiv(abs($seconds), 3600);
        $minutes = intdiv(abs($seconds) % 3600, 60);

        return 'GMT'.($seconds > 0 ? '+' : '-').$hours.($minutes > 0 ? sprintf(':%02d', $minutes) : '');
    }

    /**
     * The canonical identifier equivalent to $timezone, preferring one in the same
     * ICU region.
     *
     * A deprecated alias is equivalent to every zone sharing its rules, which can span
     * countries: Asia/Rangoon is equivalent to both Asia/Yangon and Indian/Cocos. The
     * region check picks Myanmar over the Cocos Islands. Where no equivalent shares the
     * region, the first canonical equivalent is still better than nothing.
     */
    private static function firstEquivalent(string $timezone, array $canonical): ?string
    {
        $region = IntlTimeZone::getRegion($timezone);
        $count = IntlTimeZone::countEquivalentIDs($timezone);
        $fallback = null;

        for ($index = 0; $index < $count; $index++) {
            $equivalent = IntlTimeZone::getEquivalentID($timezone, $index);

            if (! is_string($equivalent) || ! isset($canonical[$equivalent])) {
                continue;
            }

            $fallback ??= $equivalent;

            if ($region !== false && IntlTimeZone::getRegion($equivalent) === $region) {
                return $equivalent;
            }
        }

        return $fallback;
    }

    /**
     * The canonical identifier set, as a lookup keyed by identifier.
     *
     * @return array<string, int>
     */
    private static function canonicalIdentifiers(): array
    {
        static $identifiers = null;

        return $identifiers ??= array_flip(timezone_identifiers_list(DateTimeZone::ALL));
    }
}

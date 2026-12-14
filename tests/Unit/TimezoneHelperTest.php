<?php

namespace Tests\Unit;

use App\Helpers\TimezoneHelper;
use Carbon\Carbon;
use DateTimeZone;
use Tests\TestCase;

uses(TestCase::class);

// ──────────────────────────────────────────────────
// The four values that exist in production today
// ──────────────────────────────────────────────────

test('the deprecated aliases in the production users table resolve to canonical names', function (string $stored, string $expected) {
    expect(TimezoneHelper::normalize($stored))->toBe($expected);
})->with([
    'Kolkata' => ['Asia/Calcutta', 'Asia/Kolkata'],
    'Buenos Aires' => ['America/Buenos_Aires', 'America/Argentina/Buenos_Aires'],
    'Kathmandu' => ['Asia/Katmandu', 'Asia/Kathmandu'],
    'Indianapolis' => ['America/Indianapolis', 'America/Indiana/Indianapolis'],
]);

test('every production alias becomes a value Carbon can construct', function (string $stored) {
    $normalized = TimezoneHelper::normalizeOrUtc($stored);

    expect(fn () => Carbon::now($normalized))->not->toThrow(\Throwable::class);
})->with([
    'Asia/Calcutta',
    'America/Buenos_Aires',
    'Asia/Katmandu',
    'America/Indianapolis',
]);

// ──────────────────────────────────────────────────
// Normalising must never move the clock
// ──────────────────────────────────────────────────

/**
 * The comparison goes through ext-intl on both sides on purpose. Constructing a
 * DateTimeZone from the alias is exactly what throws in the Sail container, so using
 * PHP's own class here would test the bug rather than the fix.
 */
test('a rewritten identifier keeps the same offset as the one the browser sent', function (string $stored) {
    $normalized = TimezoneHelper::normalize($stored);

    $sent = \IntlTimeZone::createTimeZone($stored);
    $kept = \IntlTimeZone::createTimeZone($normalized);

    expect($kept->getRawOffset())->toBe($sent->getRawOffset())
        ->and($kept->getDSTSavings())->toBe($sent->getDSTSavings());
})->with([
    'US/Eastern',
    'Australia/Canberra',
    'Europe/Kiev',
    'Asia/Calcutta',
    'America/Buenos_Aires',
    'Asia/Katmandu',
    'America/Indianapolis',
]);

// ──────────────────────────────────────────────────
// Canonical values pass through untouched
// ──────────────────────────────────────────────────

test('an already canonical identifier is returned unchanged', function (string $timezone) {
    expect(TimezoneHelper::normalize($timezone))->toBe($timezone);
})->with([
    'Europe/Vienna',
    'Europe/Paris',
    'Asia/Karachi',
    'America/Chicago',
    'Pacific/Auckland',
    'UTC',
]);

test('a link zone is not widened to the merged zone it points at', function () {
    expect(TimezoneHelper::normalize('Africa/Ouagadougou'))->toBe('Africa/Ouagadougou')
        ->and(TimezoneHelper::normalize('America/Cayman'))->toBe('America/Cayman')
        ->and(TimezoneHelper::normalize('Europe/Amsterdam'))->toBe('Europe/Amsterdam');
});

// ──────────────────────────────────────────────────
// Fixed-offset identifiers
// ──────────────────────────────────────────────────

test('fixed offset identifiers survive even though the canonical list omits them', function (string $timezone) {
    expect(TimezoneHelper::normalize($timezone))->toBe($timezone);
})->with([
    'GMT',
    'Etc/GMT',
    'Etc/GMT+5',
    'Etc/GMT-14',
    'Etc/UTC',
]);

// ──────────────────────────────────────────────────
// Unresolvable input
// ──────────────────────────────────────────────────

test('unresolvable input normalises to null', function (?string $timezone) {
    expect(TimezoneHelper::normalize($timezone))->toBeNull();
})->with([
    'null' => null,
    'empty' => '',
    'whitespace' => '   ',
    'nonsense' => 'Not/A/Zone',
    'obsolete SystemV' => 'SystemV/EST5',
    'sql injection shaped' => "'; DROP TABLE users; --",
]);

test('unresolvable input falls back to UTC', function (?string $timezone) {
    expect(TimezoneHelper::normalizeOrUtc($timezone))->toBe('UTC');
})->with([
    'null' => null,
    'empty' => '',
    'nonsense' => 'Not/A/Zone',
]);

test('isResolvable separates values the app can honour from values it cannot', function () {
    expect(TimezoneHelper::isResolvable('Asia/Calcutta'))->toBeTrue()
        ->and(TimezoneHelper::isResolvable('Europe/Vienna'))->toBeTrue()
        ->and(TimezoneHelper::isResolvable('Not/A/Zone'))->toBeFalse()
        ->and(TimezoneHelper::isResolvable(null))->toBeFalse();
});

// ──────────────────────────────────────────────────
// Whitespace and the whole-database guarantee
// ──────────────────────────────────────────────────

test('surrounding whitespace is trimmed rather than rejected', function () {
    expect(TimezoneHelper::normalize('  Europe/Vienna  '))->toBe('Europe/Vienna');
});

test('every identifier ext-intl knows either normalises to something Carbon accepts or to null', function () {
    $enumeration = \IntlTimeZone::createTimeZoneIDEnumeration(\IntlTimeZone::TYPE_ANY);

    $unconstructible = [];

    foreach ($enumeration as $identifier) {
        $normalized = TimezoneHelper::normalize($identifier);

        if ($normalized === null) {
            continue;
        }

        try {
            new DateTimeZone($normalized);
        } catch (\Throwable) {
            $unconstructible[] = "{$identifier} -> {$normalized}";
        }
    }

    expect($unconstructible)->toBe([]);
});

// ──────────────────────────────────────────────────
// Fixed-offset bounds
// ──────────────────────────────────────────────────

/**
 * The regression that got past the first version of this file. FIXED_OFFSET_PATTERN
 * accepts two digits, but tzdb only defines Etc/GMT-14 through Etc/GMT+12, so
 * Etc/GMT+13 matched the regex, was returned unchanged, was stored by the User mutator,
 * and then threw at the first Carbon call. That is issue #493 reintroduced by its own
 * fix. The sweep above never caught it because Etc/GMT+13 is not an identifier ICU
 * enumerates, so the loop never fed it in.
 */
test('every fixed offset in the real tzdb range survives normalisation', function () {
    $rejected = [];

    for ($offset = -14; $offset <= 12; $offset++) {
        $identifier = $offset < 0 ? "Etc/GMT{$offset}" : "Etc/GMT+{$offset}";

        if (TimezoneHelper::normalize($identifier) !== $identifier) {
            $rejected[] = $identifier;
        }
    }

    expect($rejected)->toBe([]);
});

test('fixed offsets outside the real tzdb range normalise to null', function (string $identifier) {
    expect(TimezoneHelper::normalize($identifier))->toBeNull();
})->with([
    'Etc/GMT+13',
    'Etc/GMT+14',
    'Etc/GMT+99',
    'Etc/GMT-15',
    'Etc/GMT-99',
]);

/**
 * The load-bearing guarantee, stated once and fuzzed rather than argued: whatever
 * normalize() hands back must be constructible, because the User mutator stores it and
 * every read site feeds it straight to Carbon.
 */
test('normalize never returns a value Carbon cannot construct', function () {
    $candidates = [];

    for ($offset = -99; $offset <= 99; $offset++) {
        $candidates[] = $offset < 0 ? "Etc/GMT{$offset}" : "Etc/GMT+{$offset}";
    }

    foreach (['GMT', 'UTC', 'Etc/UTC', 'Etc/UCT', 'Etc/Universal', 'Etc/Zulu', 'Etc/Greenwich', 'Etc/GMT0', 'CET', 'EST5EDT', 'HST', 'Factory', 'Not/A/Zone', '', '   '] as $extra) {
        $candidates[] = $extra;
    }

    $leaked = [];

    foreach ($candidates as $candidate) {
        $normalized = TimezoneHelper::normalize($candidate);

        if ($normalized === null) {
            continue;
        }

        try {
            new DateTimeZone($normalized);
        } catch (\Throwable) {
            $leaked[] = "{$candidate} -> {$normalized}";
        }
    }

    expect($leaked)->toBe([]);
});

/**
 * Pins the documented tradeoff so it cannot change by accident. These construct on this
 * host but are absent from the canonical set, so they resolve to null and callers
 * substitute UTC, which for most of them is a real shift. Keeping them would mean
 * accepting host-dependent storage, which is the thing #493 was about.
 */
test('identifiers outside the canonical set resolve to null rather than being kept', function (string $identifier) {
    expect(TimezoneHelper::normalize($identifier))->toBeNull();
})->with([
    'CET',
    'EET',
    'MET',
    'WET',
    'EST',
    'MST',
    'HST',
    'EST5EDT',
    'CST6CDT',
    'MST7MDT',
    'PST8PDT',
    'Asia/Choibalsan',
]);

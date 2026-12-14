/**
 * The device side of the time zone hints (#495): which zone this browser reports, and
 * whether two zones keep the same clock.
 *
 * Two zones count as the same when their offsets from GMT match at four moments spread over
 * the year, so Europe/Paris and Europe/Berlin agree, an alias and its canonical name agree,
 * and Europe/Istanbul and Asia/Riyadh (both GMT+3 all year) agree as well, since a reminder
 * would arrive at the same moment in either.
 */

export function deviceTimezone() {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || '';
    } catch {
        return '';
    }
}

// Minutes ahead of GMT in zone at date, read from the zone's wall clock.
function offsetMinutes(zone, date) {
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-US', {
            timeZone: zone,
            hourCycle: 'h23',
            year: 'numeric',
            month: 'numeric',
            day: 'numeric',
            hour: 'numeric',
            minute: 'numeric',
        })
            .formatToParts(date)
            .map((part) => [part.type, part.value]),
    );
    const wallClock = Date.UTC(+parts.year, +parts.month - 1, +parts.day, +parts.hour, +parts.minute);

    // The wall clock has no seconds, so compare it with the moment cut to the minute too.
    return Math.round((wallClock - Math.floor(date.getTime() / 60000) * 60000) / 60000);
}

// A zone as the hints name it, Istanbul (GMT+3), written like TimezoneHelper::pickerOption()
// so the piggy bank pages need no zone list. The city comes from the reported name, so an
// old alias keeps its old spelling (Calcutta).
export function timezoneLabel(zone) {
    const city = zone.split('/').pop().replace(/_/g, ' ');
    const minutes = offsetMinutes(zone, new Date());

    if (minutes === 0) {
        return `${city} (GMT)`;
    }

    const hours = Math.floor(Math.abs(minutes) / 60);
    const rest = Math.abs(minutes) % 60;

    return `${city} (GMT${minutes > 0 ? '+' : '-'}${hours}${rest > 0 ? ':' + String(rest).padStart(2, '0') : ''})`;
}

export function sameTimezone(first, second) {
    if (!first || !second) {
        return false;
    }

    if (first === second) {
        return true;
    }

    try {
        const year = new Date().getUTCFullYear();

        return [0, 3, 6, 9].every((month) => {
            const moment = new Date(Date.UTC(year, month, 15, 12));

            return offsetMinutes(first, moment) === offsetMinutes(second, moment);
        });
    } catch {
        return false;
    }
}

/**
 * The hint in the Piggy bank settings card (#495). The server renders it only where a
 * reminder can go out; this decides whether the device disagrees with the account and
 * whether the user hid that device zone. Hide stores the zone and swaps the hint for a line
 * pointing to the Profile page, where it can be shown again.
 */
export function registerTimezoneDeviceHint(Alpine) {
    Alpine.data('timezoneDeviceHint', ({ saved, hiddenFor, hideUrl, labels }) => ({
        device: '',
        visible: false,
        hidden: false,
        failed: false,

        init() {
            this.device = deviceTimezone();
            this.visible = this.device !== '' && !sameTimezone(this.device, saved) && !sameTimezone(this.device, hiddenFor);
        },

        get line() {
            return labels.line.replace(':device', timezoneLabel(this.device));
        },

        async hide() {
            this.failed = false;

            try {
                const response = await fetch(hideUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify({ timezone: this.device }),
                });

                if (!response.ok) {
                    throw new Error(response.status);
                }

                this.hidden = true;
            } catch {
                this.failed = true;
            }
        },
    }));
}

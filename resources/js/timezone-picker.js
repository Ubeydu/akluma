/**
 * The searchable time zone picker behind <x-timezone-picker> (#495), built like the
 * currency picker (#643). The component renders every zone, already labelled and sorted in
 * the page language; this keeps the search, the suggestions and the keyboard.
 *
 * Picking writes the identifier into the hidden input and dispatches timezone-picked with
 * the whole option. Nothing is saved: the Profile form waits for its Save button.
 *
 * On start it looks up the zone this device reports (an alias is mapped to the listed
 * name first), suggests it, and dispatches timezone-device with that option, or null when
 * the device reports nothing the list holds. timezoneCard reads it for the mismatch hint.
 */

import { deviceTimezone, sameTimezone } from './timezone-match';

// Lowercased without accents, and with the Turkish dotless i folded, so "turkiye" finds
// "Türkiye" and "istanbul" finds "İstanbul".
function fold(text) {
    return text.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ı/g, 'i');
}

export function registerTimezonePicker(Alpine) {
    Alpine.data('timezonePicker', ({ timezones, aliases, suggested, selected, labels }) => ({
        open: false,
        query: '',
        active: 0,
        selected,
        suggested,
        deviceId: null,

        init() {
            this.$watch('query', () => {
                this.active = 0;
                this.scrollToActive();
            });

            const reported = deviceTimezone();
            const device = this.timezone(aliases[reported] ?? reported) ?? null;

            if (device) {
                this.deviceId = device.id;

                if (!this.suggested.includes(device.id)) {
                    this.suggested = [...this.suggested, device.id];
                }
            }

            this.$dispatch('timezone-device', device);
        },

        countryOf(option) {
            return option.id === this.deviceId ? [option.country, labels.device].filter(Boolean).join(' · ') : option.country;
        },

        get options() {
            if (this.query.trim() === '') {
                return [
                    ...this.suggested.map((id) => ({ key: 's-' + id, ...this.timezone(id) })),
                    ...timezones.map((timezone) => ({ key: 'a-' + timezone.id, ...timezone })),
                ];
            }

            const query = fold(this.query.trim());

            // A city starting with the query first, then a city containing it, then a match
            // on the country or the identifier only, so "istan" finds Istanbul before every
            // city in a country ending in -stan. The sort is stable, so each group keeps the
            // alphabetical order the component sent.
            const rank = (timezone) => {
                const city = fold(timezone.city);

                if (city.startsWith(query)) {
                    return 0;
                }

                return city.includes(query) ? 1 : 2;
            };

            return timezones
                .filter((timezone) => fold(timezone.city).includes(query) || fold(timezone.country).includes(query) || fold(timezone.id).includes(query))
                .sort((a, b) => rank(a) - rank(b))
                .map((timezone) => ({ key: 'm-' + timezone.id, ...timezone }));
        },

        headerAt(index) {
            if (this.query.trim() !== '') {
                return null;
            }

            if (index === 0) {
                return labels.suggested;
            }

            return index === this.suggested.length ? labels.all : null;
        },

        timezone(id) {
            return timezones.find((timezone) => timezone.id === id);
        },

        toggle() {
            this.open ? this.close(true) : this.show();
        },

        show() {
            this.open = true;
            this.query = '';
            this.$nextTick(() => {
                this.active = Math.max(0, this.options.findIndex((option) => option.id === this.selected));
                this.$refs.search.focus();
                this.scrollToActive();
            });
        },

        close(focusButton = false) {
            if (!this.open) {
                return;
            }

            this.open = false;

            if (focusButton) {
                this.$refs.button.focus();
            }
        },

        move(step) {
            const count = this.options.length;

            if (count === 0) {
                return;
            }

            this.active = (this.active + step + count) % count;
            this.scrollToActive();
        },

        scrollToActive() {
            this.$nextTick(() => {
                this.$refs.list?.querySelector(`[data-index="${this.active}"]`)?.scrollIntoView({ block: 'nearest' });
            });
        },

        pickActive() {
            const option = this.options[this.active];

            if (option) {
                this.pick(option.id);
            }
        },

        pick(id, focusButton = true) {
            const timezone = this.timezone(id);

            if (!timezone) {
                return;
            }

            this.selected = id;
            this.$refs.input.value = id;
            this.$dispatch('timezone-picked', timezone);
            this.close(focusButton);
        },
    }));

    // The Time zone card on the Profile page: the saved zone, the picked one, and the zone
    // this device reports. The mismatch hint compares the device with the saved zone, and
    // its button only fills the picker, since saving waits for Save.
    Alpine.data('timezoneCard', ({ saved, hiddenFor, labels }) => ({
        saved,
        selected: saved,
        device: null,

        get dirty() {
            return this.selected.id !== this.saved.id;
        },

        get mismatch() {
            return this.device !== null && !sameTimezone(this.device.id, this.saved.id);
        },

        // The piggy bank pages hide the hint for this device's zone; the Profile hint keeps
        // showing and offers to bring it back there.
        get hiddenOnPiggyBanks() {
            return this.mismatch && sameTimezone(this.device.id, hiddenFor);
        },

        get deviceLine() {
            return labels.differs
                .replace(':zone', `${this.device.city} (${this.device.offset})`)
                .replace(':time', this.device.time);
        },

        get useLabel() {
            return labels.use.replace(':city', this.device.city);
        },

        get nowLine() {
            return labels.now.replace(':time', this.selected.time);
        },

        useDevice() {
            this.$dispatch('timezone-picker-set', { id: this.device.id });
        },

        reset() {
            this.$dispatch('timezone-picker-set', { id: this.saved.id });
        },
    }));
}

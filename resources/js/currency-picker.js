/**
 * The searchable currency picker behind <x-currency-picker> (#643). The component renders
 * every listed currency, already named and sorted in the page language; this keeps the
 * search, the suggestions and the keyboard.
 *
 * Picking writes the code into the hidden input, fires a bubbling change event on it and
 * dispatches currency-picked with { code, decimals, note }, so each page keeps its own
 * reaction to a new currency.
 */

import { fold } from './fold';

export function registerCurrencyPicker(Alpine) {
    Alpine.data('currencyPicker', ({ currencies, suggested, selected, labels }) => ({
        open: false,
        query: '',
        active: 0,
        selected,

        init() {
            this.$watch('query', () => {
                this.active = 0;
                this.scrollToActive();
            });
        },

        get options() {
            if (this.query.trim() === '') {
                return [
                    ...suggested.map((code) => ({ key: 's-' + code, ...this.currency(code) })),
                    ...currencies.map((currency) => ({ key: 'a-' + currency.code, ...currency })),
                ];
            }

            const query = fold(this.query.trim());
            const matches = currencies.filter((currency) => fold(currency.code).includes(query) || fold(currency.name).includes(query));

            // A typed code goes first, so "usd" picks the US dollar with Enter.
            matches.sort((a, b) => (fold(b.code) === query) - (fold(a.code) === query));

            return matches.map((currency) => ({ key: 'm-' + currency.code, ...currency }));
        },

        headerAt(index) {
            if (this.query.trim() !== '') {
                return null;
            }

            if (index === 0) {
                return labels.suggested;
            }

            return index === suggested.length ? labels.all : null;
        },

        currency(code) {
            return currencies.find((currency) => currency.code === code);
        },

        toggle() {
            this.open ? this.close(true) : this.show();
        },

        show() {
            this.open = true;
            this.query = '';
            this.$nextTick(() => {
                this.active = Math.max(0, this.options.findIndex((option) => option.code === this.selected));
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
                this.pick(option.code);
            }
        },

        pick(code) {
            const currency = this.currency(code);
            this.selected = code;
            this.$refs.input.value = code;
            this.$refs.input.dispatchEvent(new Event('change', { bubbles: true }));
            this.$dispatch('currency-picked', { code, decimals: currency.decimals, note: currency.note });
            this.close(true);
        },
    }));
}

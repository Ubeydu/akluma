/**
 * What every single-box amount field does with what the saver types, and how the typed
 * amount is shown back (#1139). This is the only copy of the rule: the <x-amount-input>
 * component, the money forms of both detail pages and the Match my bank dialog call it,
 * through window.aklumaAmount (resources/js/app.js).
 *
 * A typing field follows no locale. A dot and a comma both mean "decimals start here", the
 * first one wins, at most two digits follow it, and a later sign of either kind is ignored.
 * The field takes no thousands grouping, so a sign can mean one thing only. On a currency
 * without decimals the text is cut at the first sign, because "20000.5" must never become
 * "200005". The server stays strict and accepts only the plain form "1234.56"
 * (CurrencyHelper::amountRules()).
 *
 * Showing the amount back follows the page's language, as MoneyFormatHelper does on the
 * server, with the app's own decimals (0 or 2) and not the currency's official ones.
 */

const WHOLE_DIGITS = 10;
const DECIMAL_DIGITS = 2;

/**
 * The typed text as the plain amount the server accepts.
 *
 * @param {string} value What the field holds
 * @param {boolean} hasDecimals Whether the currency has decimals in Akluma
 * @returns {string}
 */
export function cleanAmount(value, hasDecimals) {
    const typed = String(value ?? '');

    if (!hasDecimals) {
        return typed
            .replace(/[.,].*$/, '')
            .replace(/[^0-9]/g, '')
            .replace(/^0+(\d)/, '$1')
            .slice(0, WHOLE_DIGITS);
    }

    const plain = typed
        .replace(/,/g, '.')
        .replace(/[^0-9.]/g, '')
        .replace(/^0+(\d)/, '$1');
    const sign = plain.indexOf('.');

    if (sign === -1) {
        return plain.slice(0, WHOLE_DIGITS);
    }

    const whole = plain.slice(0, sign).slice(0, WHOLE_DIGITS);
    const decimals = plain.slice(sign + 1).replace(/\./g, '').slice(0, DECIMAL_DIGITS);

    return `${whole}.${decimals}`;
}

/**
 * Cleans a field in place on its input event and returns what it now holds.
 *
 * On a currency without decimals the cut needs a memory. Once "20000." is cut to "20000"
 * the field holds no trace of the sign, so the "5" typed next would be appended and make
 * "200005". The field therefore remembers the amount it was cut at and ignores what is
 * typed after it, until the saver deletes something, edits elsewhere or leaves the field.
 *
 * @param {HTMLInputElement} input
 * @param {boolean} hasDecimals Whether the currency has decimals in Akluma
 * @returns {string}
 */
export function cleanField(input, hasDecimals) {
    const typed = input.value;
    const cut = input.dataset.amountCut;

    if (!hasDecimals && /[.,]/.test(typed)) {
        input.value = cleanAmount(typed, false);

        // An empty cut would swallow every key that follows, so only an amount is remembered
        if (input.value !== '') {
            input.dataset.amountCut = input.value;
            input.addEventListener('blur', () => delete input.dataset.amountCut, { once: true });
        }

        return input.value;
    }

    if (!hasDecimals && cut !== undefined && typed.length > cut.length && typed.startsWith(cut)) {
        input.value = cut;

        return cut;
    }

    delete input.dataset.amountCut;
    input.value = cleanAmount(typed, hasDecimals);

    return input.value;
}

/**
 * A number as money in the page's language, or an empty string when it cannot be formatted.
 *
 * @param {number} amount
 * @param {string} currency The currency's code
 * @param {boolean} hasDecimals Whether the currency has decimals in Akluma
 * @returns {string}
 */
export function formatAmount(amount, currency, hasDecimals) {
    const digits = hasDecimals ? DECIMAL_DIGITS : 0;

    try {
        return new Intl.NumberFormat(document.documentElement.lang || 'en', {
            style: 'currency',
            currency,
            minimumFractionDigits: digits,
            maximumFractionDigits: digits,
        }).format(amount);
    } catch (error) {
        return '';
    }
}

/**
 * The amount a field holds, shown back as money, so the saver sees what Akluma understood
 * before anything is saved. Empty while the field holds no amount.
 *
 * @param {string} value What the field holds, already cleaned
 * @param {string} currency The currency's code
 * @param {boolean} hasDecimals Whether the currency has decimals in Akluma
 * @returns {string}
 */
export function amountEcho(value, currency, hasDecimals) {
    const typed = String(value ?? '');

    if (!currency || !/^(\d+\.?\d{0,2}|\.\d{1,2})$/.test(typed)) {
        return '';
    }

    return formatAmount(Number(typed), currency, hasDecimals);
}

/**
 * Writes a field's echo line: the element whose data-amount-echo-for names the field's id
 * and whose data-currency names the currency. A field without such a line has no echo,
 * because a preview or a confirmation already shows its amount before anything is saved.
 *
 * @param {HTMLInputElement} input
 */
export function refreshAmountEcho(input) {
    const line = input.id ? document.querySelector(`[data-amount-echo-for="${input.id}"]`) : null;

    if (!line) {
        return;
    }

    const text = amountEcho(input.value, line.dataset.currency, input.dataset.decimals === '1');

    line.textContent = text;
    line.classList.toggle('hidden', text === '');
}

/**
 * Keeps every echo line on the page current: after each keystroke in its field, after a
 * form reset, and when a page says the currency changed (the amount-echo-refresh event).
 * The keystroke listener sits on the document, so it runs after the field's own handler
 * has cleaned the value.
 */
export function registerAmountEchoes() {
    const refreshAll = () => document.querySelectorAll('[data-amount-echo-for]').forEach((line) => {
        const input = document.getElementById(line.dataset.amountEchoFor);

        if (input) {
            refreshAmountEcho(input);
        }
    });

    document.addEventListener('input', (event) => {
        if (event.target instanceof HTMLInputElement && event.target.matches('[data-amount-input]')) {
            refreshAmountEcho(event.target);
        }
    });
    document.addEventListener('reset', () => setTimeout(refreshAll));
    window.addEventListener('amount-echo-refresh', refreshAll);

    refreshAll();
}

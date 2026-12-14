/**
 * Live password checks for the sign-in and profile forms (#592).
 *
 * The patterns are the ones Illuminate\Validation\Rules\Password uses, so a tick here
 * means the server would accept that rule too. The server still validates every submit;
 * these checks only save a round trip that would certainly fail.
 */
export function passwordRuleMet(test, value, min) {
    switch (test) {
        case 'min': return [...value].length >= min;
        case 'mixedCase': return /(\p{Ll}+.*\p{Lu})|(\p{Lu}+.*\p{Ll})/u.test(value);
        case 'letters': return /\p{L}/u.test(value);
        case 'numbers': return /\p{N}/u.test(value);
        case 'symbols': return /\p{Z}|\p{S}|\p{P}/u.test(value);
        default: return true;
    }
}

/**
 * Alpine state for a form that sets a new password. `ready` turns true once every rule the
 * checklist lists is met, the two passwords match, and every field in `required` has text.
 * The rules are read from the checklist itself (data-tests, data-min), which reads them from
 * Password::defaults(), so the button and the ticks always agree.
 */
export function registerPasswordForm(Alpine) {
    Alpine.data('passwordForm', ({ checklist, password, confirm, required = [] }) => ({
        ready: false,

        init() {
            const update = () => { this.ready = this.check(); };

            [password, confirm, ...required].forEach((id) => {
                const field = document.getElementById(id);
                field?.addEventListener('input', update);
                field?.addEventListener('change', update);
            });

            update();
        },

        check() {
            const list = document.getElementById(checklist);
            const tests = JSON.parse(list?.dataset.tests ?? '[]');
            const min = Number(list?.dataset.min ?? 0);
            const value = document.getElementById(password)?.value ?? '';
            const confirmation = document.getElementById(confirm)?.value ?? '';

            return tests.every((test) => passwordRuleMet(test, value, min))
                && confirmation !== ''
                && confirmation === value
                && required.every((id) => (document.getElementById(id)?.value ?? '').trim() !== '');
        },
    }));
}

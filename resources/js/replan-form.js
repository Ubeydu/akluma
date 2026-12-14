/**
 * "Change Your Plan" on a scheduled piggy bank's page (#573).
 *
 * The saver picks what to change (the amount per saving or the goal) and types a value. The
 * server answers with the whole preview, already formatted and translated, so this component
 * does no money or date arithmetic: it only keeps what was typed and shows what came back.
 *
 * The preview is asked for half a second after the last keystroke, and at once when the form
 * opens or the mode changes, with an empty value, which answers with the helper line alone.
 * The page changes in place when a saving is ticked or money moves, so a helper line
 * rendered with the page would go stale in the same tab.
 *
 * The list of every new saving is not part of that answer. It is asked for when the saver
 * opens it, with the same mode and value and a flag, and it closes whenever the preview on
 * screen is replaced, so the rows never belong to another plan than the sentence above them.
 */

const TYPING_PAUSE = 500;

export function registerReplanForm(Alpine) {
    Alpine.data('replanForm', ({ previewUrl, writeUrl, locked, canChangeGoal, labels }) => ({
        labels,
        canChangeGoal,
        locked,
        open: false,
        mode: 'amount',
        value: '',
        helper: '',
        preview: null,
        error: null,
        // Set when a write found the plan changed: the preview on screen is then the fresh one
        notice: null,
        loading: false,
        // Whether the list of the new savings is open; its rows arrive in preview.rows
        listOpen: false,
        confirming: false,
        writing: false,
        // Set when a write failed without writing anything: the plan on screen can be confirmed again
        retry: false,
        // Raised with every request, so an older answer never replaces a newer one
        requestId: 0,
        typingTimer: null,

        // A saver without Premium sees the lock panel in place of the goal field
        get showsLock() {
            return this.mode === 'goal' && !this.canChangeGoal;
        },

        get finishes() {
            return this.preview !== null && this.preview.outcome === 'completes';
        },

        get canConfirm() {
            return !this.locked
                && !this.loading
                && (this.error === null || this.retry)
                && this.value !== ''
                && this.preview !== null
                && this.preview.outcome !== 'unchanged';
        },

        toggle() {
            this.open = !this.open;

            if (this.open) {
                this.requestPreview();
            }
        },

        // The settings card's "Change your goal or amount" link: bring the form into view, open
        openFromLink() {
            if (!this.locked && !this.open) {
                this.toggle();
            }

            this.$nextTick(() => this.$root.scrollIntoView({ block: 'start', behavior: 'smooth' }));
        },

        setMode(mode) {
            if (this.mode === mode) {
                return;
            }

            clearTimeout(this.typingTimer);
            this.mode = mode;
            this.value = '';
            this.helper = '';
            this.preview = null;
            this.error = null;
            this.retry = false;
            this.notice = null;
            this.loading = false;
            this.listOpen = false;
            this.requestId++;

            if (!this.showsLock) {
                this.requestPreview();
            }
        },

        onInput() {
            clearTimeout(this.typingTimer);
            this.error = null;
            this.retry = false;
            this.notice = null;
            this.listOpen = false;
            // An answer still on its way describes the value that was just replaced
            this.requestId++;

            if (this.value === '') {
                this.preview = null;
                this.requestPreview();

                return;
            }

            this.loading = true;
            this.typingTimer = setTimeout(() => this.requestPreview(), TYPING_PAUSE);
        },

        async requestPreview() {
            const requestId = ++this.requestId;
            this.loading = this.value !== '';
            this.listOpen = false;
            this.retry = false;

            const { response, data } = await this.post(previewUrl, { mode: this.mode, value: this.value });

            if (requestId !== this.requestId) {
                return;
            }

            this.loading = false;

            if (response && response.ok) {
                this.helper = data.helper ?? this.helper;
                this.preview = data.outcome ? data : null;
                this.error = null;

                return;
            }

            this.preview = null;
            this.error = this.refusal(response, data);
        },

        // Opens or closes the list of the new savings. The rows are asked for on the first
        // opening of each preview; the answer is that preview again with its rows, so the
        // sentence and the list always describe one plan.
        async toggleList() {
            if (this.listOpen) {
                this.listOpen = false;

                return;
            }

            this.listOpen = true;

            if (this.preview.rows) {
                return;
            }

            const requestId = this.requestId;
            const { response, data } = await this.post(previewUrl, { mode: this.mode, value: this.value, list: true });

            if (requestId !== this.requestId) {
                return;
            }

            if (response && response.ok && data.rows) {
                this.helper = data.helper ?? this.helper;
                this.preview = data;

                return;
            }

            this.listOpen = false;

            // The plan changed meanwhile into one that has no list, because it now completes
            // the piggy bank: the answer is that fresh preview, not a refusal
            if (response && response.ok && data.outcome) {
                this.helper = data.helper ?? this.helper;
                this.preview = data;
                this.error = null;

                return;
            }

            this.error = this.refusal(response, data);
        },

        confirm() {
            if (this.canConfirm) {
                this.confirming = true;
            }
        },

        // Sends the fingerprint of the preview on screen. The server writes the plan only when
        // it is still that plan; otherwise it answers 409 with the fresh preview, which
        // replaces the one on screen under a notice, and nothing was written.
        async write() {
            if (this.writing || this.preview === null) {
                return;
            }

            this.writing = true;
            this.retry = false;
            this.requestId++;

            const { response, data } = await this.post(writeUrl, {
                mode: this.mode,
                value: this.value,
                fingerprint: this.preview.fingerprint,
            });

            if (response && response.ok && data.redirect) {
                // The page it loads shows the message the server flashed
                window.location.assign(data.redirect);

                return;
            }

            this.confirming = false;
            this.writing = false;

            if (response && response.status === 409) {
                this.helper = data.helper ?? this.helper;
                this.preview = data;
                this.notice = data.notice;
                this.error = null;
                this.listOpen = false;

                return;
            }

            // The server failed without writing anything (it says so in its own sentence), so
            // the plan stays on screen and "try again" needs no retyping (#1139)
            if (response && response.status >= 500) {
                this.error = this.refusal(response, data);
                this.retry = true;

                return;
            }

            this.preview = null;
            this.error = this.refusal(response, data);
        },

        async post(url, body) {
            try {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify(body),
                });

                return { response, data: await response.json() };
            } catch (error) {
                // A signed-out request is redirected to the sign-in page, whose answer is not JSON
                return { response: null, data: {} };
            }
        },

        // A service refusal answers { error }, a validation refusal { message, errors }
        refusal(response, data) {
            if (!response || response.redirected || response.status === 401 || response.status === 419) {
                return this.labels.sessionExpired;
            }

            if (data.error) {
                return data.error;
            }

            const fieldErrors = Object.values(data.errors ?? {});

            return fieldErrors.length > 0 ? fieldErrors[0][0] : (data.message ?? this.labels.sessionExpired);
        },
    }));
}

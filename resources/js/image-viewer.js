/**
 * The in-page picture viewer (#771). Chat pictures open on top of the page instead of in
 * a new tab: their links point to the private bucket's own address, and inside the
 * Android app a link to another site leaves the app for Chrome. The viewer never
 * navigates. It closes with its X, a tap outside the picture, Escape, or the phone's
 * back button, and steps between a message's pictures with arrows, arrow keys or a
 * swipe.
 *
 * Open it from anywhere with:
 *   window.dispatchEvent(new CustomEvent('open-image-viewer', { detail: { urls, index } }))
 */
const SWIPE_MIN_PX = 50;

export function openImageViewer(urls, index = 0) {
    window.dispatchEvent(new CustomEvent('open-image-viewer', { detail: { urls, index } }));
}

export function registerImageViewer(Alpine) {
    Alpine.data('imageViewer', () => ({
        open: false,
        urls: [],
        index: 0,
        swipeStartX: null,
        pushedHistory: false,
        returnFocus: null,

        init() {
            window.addEventListener('open-image-viewer', (event) => this.show(event.detail.urls, event.detail.index ?? 0));
            window.addEventListener('popstate', () => {
                if (this.open && this.pushedHistory) {
                    this.pushedHistory = false;
                    this.close(false);
                }
            });
        },

        get current() {
            return this.urls[this.index] ?? null;
        },

        get several() {
            return this.urls.length > 1;
        },

        show(urls, index) {
            if (!urls?.length) {
                return;
            }
            this.urls = urls;
            this.index = Math.min(Math.max(index, 0), urls.length - 1);
            this.returnFocus = document.activeElement;
            this.open = true;
            document.documentElement.classList.add('overflow-hidden');
            // The phone's back button closes the viewer instead of leaving the page.
            window.history.pushState({ imageViewer: true }, '');
            this.pushedHistory = true;
            this.$nextTick(() => this.$refs.close.focus());
        },

        close(goBack = true) {
            if (!this.open) {
                return;
            }
            this.open = false;
            document.documentElement.classList.remove('overflow-hidden');
            if (goBack && this.pushedHistory) {
                this.pushedHistory = false;
                window.history.back();
            }
            this.returnFocus?.focus?.();
        },

        previous() {
            if (this.several) {
                this.index = (this.index - 1 + this.urls.length) % this.urls.length;
            }
        },

        next() {
            if (this.several) {
                this.index = (this.index + 1) % this.urls.length;
            }
        },

        /**
         * Listens in the capture phase, before anything else on the page, and keeps the
         * keys it handles to itself: Escape closes the picture, not the chat panel under it.
         */
        keydown(event) {
            if (!this.open || !['Escape', 'ArrowLeft', 'ArrowRight'].includes(event.key)) {
                return;
            }
            event.stopPropagation();
            event.preventDefault();
            if (event.key === 'Escape') {
                this.close();
            } else if (event.key === 'ArrowLeft') {
                this.previous();
            } else {
                this.next();
            }
        },

        swipeStart(event) {
            this.swipeStartX = event.clientX;
        },

        swipeEnd(event) {
            if (this.swipeStartX === null) {
                return;
            }
            const distance = event.clientX - this.swipeStartX;
            this.swipeStartX = null;
            if (Math.abs(distance) >= SWIPE_MIN_PX) {
                distance > 0 ? this.previous() : this.next();
            }
        },
    }));
}

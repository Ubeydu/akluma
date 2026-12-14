/**
 * Engagement heartbeat (#434).
 *
 * Measures how long the page is actually visible and reports it to the
 * server in ~45s slices, attributed to 'app' (TWA) or 'web'.
 *
 * TWA detection is tab-scoped: the android-app:// referrer (or the
 * ?source=twa fallback) only appears on the launch navigation, so it is
 * remembered in sessionStorage, which lives exactly as long as the tab —
 * the TWA is one tab, so the flag never leaks into ordinary browser tabs
 * or later days.
 */

const HEARTBEAT_INTERVAL_MS = 45000;
const LAUNCH_REFERRER_PREFIX = 'android-app://com.akluma.app';
const TWA_STORAGE_KEY = 'akluma_twa';

const endpoint = document.querySelector('meta[name="heartbeat-url"]')?.content;
const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;

/**
 * Detection runs on EVERY page, including guest pages (the TWA lands on the
 * welcome page, and a tester may register before any authenticated page
 * loads). The twa_launch cookie is the server's bridge for launch signals
 * that a redirect stripped before this page rendered (the TWA opens the
 * root URL, which 302s to /{locale}). Consume it into tab-scoped storage
 * and delete it so ordinary browser tabs cannot inherit it. Pinging below
 * stays gated on the heartbeat-url meta, which only authenticated layouts
 * render.
 */
if (
    document.referrer.startsWith(LAUNCH_REFERRER_PREFIX) ||
    new URLSearchParams(window.location.search).get('source') === 'twa' ||
    document.cookie.split('; ').includes('twa_launch=1')
) {
    try {
        sessionStorage.setItem(TWA_STORAGE_KEY, '1');
    } catch {
        // Storage unavailable (rare); this tab will report as web.
    }
    document.cookie = 'twa_launch=; Max-Age=0; path=/';
}

/**
 * Purchase elements are hidden from the first paint by partials/purchase-gate
 * (#986) and shown only on a positive "ordinary browser" verdict: not running
 * as an installed app (display-mode: standalone matches inside the Play app
 * too, checked on a phone on 2026-11-03) and no TWA flag in this tab. Any
 * exception leaves them hidden. window.aklumaInBrowser carries the verdict
 * for the checkout (#985), which reads it on click.
 */
window.aklumaInBrowser = false;
try {
    if (
        !window.matchMedia('(display-mode: standalone)').matches &&
        sessionStorage.getItem(TWA_STORAGE_KEY) !== '1'
    ) {
        document.querySelectorAll('[data-purchase-href]').forEach((link) => {
            link.href = link.dataset.purchaseHref;
        });
        document.documentElement.classList.add('akluma-browser');
        window.aklumaInBrowser = true;
    }
} catch {
    // Unknown context; purchase elements stay hidden.
}

/**
 * Inside the Android app, anything that invites the visitor to install it is
 * noise (the Google Play badge on the welcome page). The same holds when the
 * site runs as a web app installed from the browser, which display-mode:
 * standalone reports (#400). That signal only hides content; it never sets
 * the TWA flag, because an installed web app is not the Play app and must
 * keep reporting as 'web'. It is checked first so it still hides if
 * sessionStorage throws. Detection lives here and nowhere else, so views opt
 * out with a data attribute rather than repeating the referrer / cookie
 * logic. This is a module script, so the DOM is parsed by the time it runs.
 */
if (
    window.matchMedia('(display-mode: standalone)').matches ||
    sessionStorage.getItem(TWA_STORAGE_KEY) === '1'
) {
    document.querySelectorAll('[data-hide-in-twa]').forEach((element) => {
        element.hidden = true;
    });
}

if (endpoint) {
    let source = 'web';
    try {
        source = sessionStorage.getItem(TWA_STORAGE_KEY) === '1' ? 'app' : 'web';
    } catch {
        // Keep 'web'.
    }

    /**
     * Time is accumulated per animation frame rather than from visibility
     * events: the browser only draws frames while the page is actually on
     * screen, so screen-off, hidden tabs, and covered windows all stop the
     * clock even when no visibilitychange event fires (Android Chrome does
     * not reliably fire it on screen-off). Frame gaps above the threshold
     * are treated as not-on-screen and discarded.
     */
    const MAX_FRAME_GAP_MS = 1000;

    let lastFrameAt = null;
    let accumulatedMs = 0;

    const onFrame = (now) => {
        if (lastFrameAt !== null) {
            const gap = now - lastFrameAt;
            if (gap < MAX_FRAME_GAP_MS) {
                accumulatedMs += gap;
            }
        }
        lastFrameAt = now;
        requestAnimationFrame(onFrame);
    };
    requestAnimationFrame(onFrame);

    const collectSeconds = () => {
        const seconds = Math.floor(accumulatedMs / 1000);
        accumulatedMs -= seconds * 1000;
        return seconds;
    };

    const sendPing = (seconds, useBeacon = false) => {
        if (useBeacon && navigator.sendBeacon) {
            const data = new FormData();
            data.append('_token', csrfToken);
            data.append('seconds', String(seconds));
            data.append('source', source);
            navigator.sendBeacon(endpoint, data);
            return;
        }

        fetch(endpoint, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                Accept: 'application/json',
            },
            body: JSON.stringify({ seconds, source }),
            keepalive: true,
        }).catch(() => {});
    };

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            const seconds = collectSeconds();
            if (seconds > 0) {
                sendPing(seconds, true);
            }
        }
    });

    window.addEventListener('pagehide', () => {
        const seconds = collectSeconds();
        if (seconds > 0) {
            sendPing(seconds, true);
        }
    });

    setInterval(() => {
        const seconds = collectSeconds();
        if (seconds > 0) {
            sendPing(seconds);
        }
    }, HEARTBEAT_INTERVAL_MS);

    // Immediate zero-second ping: stamps the day's source flag even for
    // visits shorter than one interval.
    sendPing(0);
}

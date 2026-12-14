/**
 * The support chat's Echo connection (#771). Echo and pusher-js load only when a chat
 * panel or inbox asks for them, so pages where nobody opens the chat never connect to
 * Reverb. The settings come from the page at runtime (key, host, port, scheme), because
 * the production image is built without VITE_* values.
 */
let connection = null;

export function connectEcho(settings) {
    if (!settings) {
        return Promise.resolve(null);
    }

    connection ??= Promise.all([import('laravel-echo'), import('pusher-js')])
        .then(([{ default: Echo }, { default: Pusher }]) => {
            window.Pusher = Pusher;

            return new Echo({
                broadcaster: 'reverb',
                key: settings.key,
                wsHost: settings.host,
                wsPort: settings.port,
                wssPort: settings.port,
                forceTLS: settings.scheme === 'https',
                enabledTransports: ['ws', 'wss'],
            });
        })
        .catch(() => {
            connection = null;

            return null;
        });

    return connection;
}

const WHISPER_EVERY_MS = 3000;
const TYPING_SHOWN_FOR_MS = 5000;

/**
 * Typing indicators over a conversation channel (#771). Whispers go from browser to
 * browser through Reverb and are never stored. Each side whispers at most every 3
 * seconds while typing, and the other side shows the indicator until 5 seconds after
 * the last whisper or until the message itself arrives.
 */
export function typingSignal(channel, sender, onOtherSideTyping) {
    let lastWhisperAt = 0;
    let hideTimer = null;

    channel.listenForWhisper('typing', (event) => {
        if (event.sender === sender) {
            return;
        }
        onOtherSideTyping(true);
        clearTimeout(hideTimer);
        hideTimer = setTimeout(() => onOtherSideTyping(false), TYPING_SHOWN_FOR_MS);
    });

    return {
        typed() {
            if (Date.now() - lastWhisperAt < WHISPER_EVERY_MS) {
                return;
            }
            lastWhisperAt = Date.now();
            channel.whisper('typing', { sender });
        },
        sent() {
            lastWhisperAt = 0;
        },
        stopShowing() {
            clearTimeout(hideTimer);
            onOtherSideTyping(false);
        },
    };
}

/**
 * Calls onReconnect each time the socket comes back after a drop, so the caller can
 * fetch the messages it missed. The first connection does not count.
 */
export function onReconnect(echo, onReconnect) {
    let connectedBefore = false;
    echo.connector.pusher.connection.bind('connected', () => {
        if (connectedBefore) {
            onReconnect();
        }
        connectedBefore = true;
    });
}

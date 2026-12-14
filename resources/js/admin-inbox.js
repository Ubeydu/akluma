/**
 * The founder's inbox, live (#771). Three small components share one Echo connection:
 *
 * - inboxBadge, on the sidebar's Inbox entry on every admin page, listens on chat.inbox
 *   and re-announces each change as a chat-inbox-changed window event with the new count.
 * - inboxList reloads its rows from the server on that event, so the list stays one
 *   Blade partial rather than a second copy in JavaScript.
 * - inboxThread listens on the open conversation's channel, shows new messages, marks
 *   the person's messages read while the page is visible, and sends replies without a
 *   page reload.
 * - founderPresence, in the header of every admin page, keeps the founder "online" for
 *   users' chat panels while this tab is visible and in use (FounderPresenceService).
 */
import { connectEcho, onReconnect, typingSignal } from './chat-echo';
import { growTextarea } from './grow-textarea';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content;

const announce = (detail) => window.dispatchEvent(new CustomEvent('chat-inbox-changed', { detail }));

const PING_EVERY_MS = 30000;
const IDLE_AFTER_MS = 5 * 60 * 1000;

export function registerAdminInbox(Alpine) {
    Alpine.data('founderPresence', ({ url }) => ({
        online: false,
        lastActivity: Date.now(),

        init() {
            ['pointerdown', 'pointermove', 'keydown', 'scroll'].forEach((type) => {
                window.addEventListener(type, () => this.activity(), { passive: true, capture: true });
            });
            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible') {
                    this.activity();
                } else {
                    this.away();
                }
            });
            window.addEventListener('pagehide', () => this.away());
            setInterval(() => this.tick(), PING_EVERY_MS);
            this.tick();
        },

        activity() {
            this.lastActivity = Date.now();
            if (!this.online && document.visibilityState === 'visible') {
                this.tick();
            }
        },

        tick() {
            const active = document.visibilityState === 'visible' && Date.now() - this.lastActivity < IDLE_AFTER_MS;
            if (active) {
                this.send('active');
                this.online = true;
            } else if (this.online) {
                this.away();
            }
        },

        /**
         * sendBeacon, because a fetch can be cut off while the tab is closing.
         */
        away() {
            if (!this.online) {
                return;
            }
            this.online = false;
            const data = new FormData();
            data.append('_token', csrfToken());
            data.append('state', 'away');
            navigator.sendBeacon(url, data);
        },

        send(state) {
            fetch(url, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
                body: JSON.stringify({ state }),
            }).catch(() => {});
        },
    }));

    Alpine.data('inboxBadge', ({ count, reverb }) => ({
        count,

        async init() {
            window.addEventListener('chat-inbox-changed', (event) => {
                if (typeof event.detail?.unread_conversations === 'number') {
                    this.count = event.detail.unread_conversations;
                }
            });

            const echo = await connectEcho(reverb);
            echo?.private('chat.inbox').listen('.inbox.changed', announce);
        },
    }));

    Alpine.data('inboxList', ({ url }) => ({
        loading: null,

        init() {
            window.addEventListener('chat-inbox-changed', () => this.reload());
        },

        reload() {
            this.loading ??= fetch(url, { headers: { Accept: 'text/html' } })
                .then((response) => (response.ok ? response.text() : null))
                .then((html) => {
                    if (html !== null) {
                        this.$el.innerHTML = html;
                    }
                })
                .catch(() => {})
                .finally(() => {
                    this.loading = null;
                });
        },
    }));

    Alpine.data('inboxThread', ({ conversationId, messagesUrl, replyUrl, reverb, knownIds, adminIds, seenId, sendFailed, maxPictures }) => {
        // Outside Alpine's reactive state, which would wrap Pusher's channel in a proxy.
        let typing = null;

        return {
            incoming: [],
            pending: [],
            loadedAt: Date.now(),
            adminIds: [...adminIds],
            seenId,
            personTyping: false,
            known: new Set(knownIds),
            lastId: knownIds.length ? Math.max(...knownIds) : 0,
            body: '',
            sending: false,
            error: '',
            unseen: false,

            async init() {
                this.scrollDown();
                document.addEventListener('visibilitychange', () => {
                    if (document.visibilityState === 'visible' && this.unseen) {
                        this.catchUp();
                    }
                    this.reloadIfStale();
                });
                setInterval(() => this.reloadIfStale(), 60000);

                const echo = await connectEcho(reverb);
                if (!echo) {
                    return;
                }
                const channel = echo.private(`chat.conversation.${conversationId}`).listen('.message.sent', (message) => {
                    this.add([message]);
                    if (message.sender === 'user') {
                        typing?.stopShowing();
                        this.unseen = true;
                        if (document.visibilityState === 'visible') {
                            this.catchUp();
                        }
                    }
                });
                // "Seen" moves to the newest of the founder's replies the person has read.
                channel.listen('.messages.read', (event) => {
                    if (event.reader !== 'user') {
                        return;
                    }
                    const read = this.adminIds.filter((id) => id <= event.up_to);
                    if (read.length) {
                        this.seenId = Math.max(...read);
                    }
                });
                typing = typingSignal(channel, 'admin', (isTyping) => {
                    this.personTyping = isTyping;
                    if (isTyping) {
                        this.scrollDown();
                    }
                });
                onReconnect(echo, () => this.catchUp());
            },

            add(messages) {
                messages.forEach((message) => {
                    if (this.known.has(message.id)) {
                        return;
                    }
                    this.known.add(message.id);
                    if (message.sender === 'admin') {
                        this.adminIds.push(message.id);
                    }
                    this.lastId = Math.max(this.lastId, message.id);
                    this.incoming.push(message);
                });
                this.scrollDown();
            },

            /**
             * Fetches anything newer than the last message shown. The server marks the
             * person's messages read on this call, so the list and the count catch up too.
             */
            /**
             * Picture links last an hour. A thread page older than 50 minutes reloads when
             * nothing is being written, so no picture ever shows broken.
             */
            reloadIfStale() {
                const stale = Date.now() - this.loadedAt > 50 * 60 * 1000;
                if (stale && document.visibilityState === 'visible' && this.body.trim() === '' && this.pending.length === 0) {
                    window.location.reload();
                }
            },

            addPictures(event) {
                const chosen = Array.from(event.target.files ?? []);
                event.target.value = '';
                this.error = '';
                if (this.pending.length + chosen.length > maxPictures) {
                    this.error = `You can send up to ${maxPictures} pictures at a time.`;
                }
                chosen.slice(0, maxPictures - this.pending.length).forEach((file) => {
                    this.pending.push({ file, url: URL.createObjectURL(file) });
                });
            },

            removePicture(index) {
                URL.revokeObjectURL(this.pending[index].url);
                this.pending.splice(index, 1);
            },

            async catchUp() {
                try {
                    const response = await fetch(`${messagesUrl}?after=${this.lastId}`, { headers: { Accept: 'application/json' } });
                    if (!response.ok) {
                        return;
                    }
                    const data = await response.json();
                    this.add(data.messages);
                    this.unseen = false;
                    announce({ conversation_id: conversationId, unread_conversations: data.unread_conversations });
                } catch {
                    // The next message or reconnect tries again.
                }
            },

            async reply() {
                const body = this.body.trim();
                if ((body === '' && this.pending.length === 0) || this.sending) {
                    return;
                }
                this.sending = true;
                this.error = '';

                try {
                    const payload = new FormData();
                    payload.append('body', body);
                    this.pending.forEach((picture) => payload.append('images[]', picture.file));
                    const response = await fetch(replyUrl, {
                        method: 'POST',
                        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken() },
                        body: payload,
                    });
                    const data = await response.json().catch(() => ({}));
                    if (!response.ok) {
                        const pictureError = Object.entries(data.errors ?? {}).find(([field]) => field.startsWith('images'))?.[1]?.[0];
                        this.error = data.errors?.body?.[0] ?? pictureError ?? sendFailed;
                        return;
                    }
                    this.body = '';
                    this.$nextTick(() => growTextarea(this.$refs.reply));
                    this.pending.forEach((picture) => URL.revokeObjectURL(picture.url));
                    this.pending = [];
                    typing?.sent();
                    this.add([data.data]);
                } catch {
                    this.error = sendFailed;
                } finally {
                    this.sending = false;
                }
            },

            time(message) {
                return new Date(message.created_at).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit', hour12: false });
            },

            scrollDown() {
                this.$nextTick(() => {
                    this.$refs.thread.scrollTop = this.$refs.thread.scrollHeight;
                });
            },

            typed() {
                growTextarea(this.$refs.reply);
                typing?.typed();
            },
        };
    });
}

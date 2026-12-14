/**
 * The support chat panel (#771), mounted by resources/views/partials/support-chat.blade.php.
 *
 * It opens only on the open-support-chat event, which the header icons and the Get Help
 * entries dispatch. Messages load when it opens and after each send. Once the person has a
 * conversation, the page also listens on its Reverb channel, open or closed, so a reply
 * arrives at once and the icon's badge counts it. Founder messages are marked read only
 * while the panel is open and the page is visible, so "read" means the person could see
 * them.
 */

import { connectEcho, onReconnect, typingSignal } from './chat-echo';
import { growTextarea } from './grow-textarea';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content;

async function request(url, options = {}) {
    const response = await fetch(url, {
        ...options,
        headers: {
            Accept: 'application/json',
            // FormData sets its own multipart content type.
            ...(options.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }),
            'X-CSRF-TOKEN': csrfToken(),
            ...options.headers,
        },
    });

    return response;
}

export function registerSupportChat(Alpine) {
    Alpine.data('supportChat', ({ urls, isGuest, reverb, conversationId, maxLength, maxPictures, labels }) => {
        // Outside Alpine's reactive state, which would wrap Pusher's channel in a proxy.
        let typing = null;

        return {
            open: false,
            tall: false,
            founderTyping: false,
            pending: [],
            loadedAt: null,
            founderOnlineUntil: null,
            now: Date.now(),
            listeningForPresence: false,
            started: null,
            conversationId,
            channelName: null,
            messages: [],
            body: '',
            email: '',
            website: '',
            emailError: '',
            sending: false,
            sendError: '',
            loadError: false,
            maxLength,
            labels,

            init() {
                document.addEventListener('visibilitychange', () => this.markRead());
                setInterval(() => {
                    this.now = Date.now();
                }, 5000);
                setInterval(() => this.refreshIfStale(), 60000);
                this.openFromLink();
                this.subscribe();
            },

            /**
             * A reply email links to a page with ?chat=open, so the person who clicked it lands
             * in the conversation. The parameter is removed at once, so a reload or a shared
             * address does not open the chat again by itself.
             */
            openFromLink() {
                const url = new URL(window.location.href);
                if (url.searchParams.get('chat') !== 'open') {
                    return;
                }
                url.searchParams.delete('chat');
                window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
                this.show();
            },

            /**
             * A guest who has not written yet gives an email with the first message.
             */
            get needsEmail() {
                return isGuest && this.started === false;
            },

            /**
             * "Online now" while the founder's inbox is open, visible and in use. The panel
             * counts down to online_until by itself, so it turns to away even if the founder's
             * browser never says goodbye.
             */
            get founderOnline() {
                return this.founderOnlineUntil !== null && this.founderOnlineUntil > this.now;
            },

            /**
             * "Seen" goes under the newest of the person's messages the founder has read.
             */
            get seenId() {
                const read = this.messages.filter((message) => message.sender === 'user' && message.read_at !== null);

                return read.length ? read[read.length - 1].id : null;
            },

            get lastId() {
                return this.messages.length ? this.messages[this.messages.length - 1].id : 0;
            },

            /**
             * Messages with a day label before the first message of each day and a time under
             * each, both in the page language.
             */
            get items() {
                const locale = document.documentElement.lang || undefined;
                const today = new Date().toDateString();
                const todayLabel = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(0, 'day');
                let previousDay = null;

                return this.messages.map((message) => {
                    const sentAt = new Date(message.created_at);
                    const day = sentAt.toDateString();
                    const dayLabel = day === previousDay
                        ? null
                        : (day === today ? todayLabel.charAt(0).toLocaleUpperCase(locale) + todayLabel.slice(1) : sentAt.toLocaleDateString(locale, { day: 'numeric', month: 'long', year: 'numeric' }));
                    previousDay = day;

                    return {
                        key: message.id,
                        message,
                        day: dayLabel,
                        time: sentAt.toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' }),
                    };
                });
            },

            get canSend() {
                return !this.sending && (this.body.trim() !== '' || this.pending.length > 0);
            },

            async show() {
                this.refreshIfStale();
                this.open = true;
                document.body.classList.add('overflow-hidden', 'sm:overflow-auto');
                this.$nextTick(() => this.$refs.input.focus());
                this.listenForPresence();
                await this.load();
            },

            /**
             * Once the panel has been opened, it follows the founder's status live on a public
             * channel. Pages where nobody opens the chat never connect.
             */
            async listenForPresence() {
                if (this.listeningForPresence) {
                    return;
                }
                this.listeningForPresence = true;
                const echo = await connectEcho(reverb);
                echo?.channel('chat.founder-status').listen('.presence.changed', (status) => {
                    this.setFounderOnlineUntil(status.online_until);
                });
            },

            setFounderOnlineUntil(value) {
                this.founderOnlineUntil = value ? new Date(value).getTime() : null;
                this.now = Date.now();
            },

            hide() {
                this.open = false;
                document.body.classList.remove('overflow-hidden', 'sm:overflow-auto');
            },

            /**
             * Listens for new messages for as long as the page is open, once a conversation
             * exists. People who never wrote have no conversation, so their pages never
             * connect to Reverb.
             */
            async subscribe() {
                if (this.conversationId === null || this.channelName !== null) {
                    return;
                }
                this.channelName = `chat.conversation.${this.conversationId}`;
                const echo = await connectEcho(reverb);
                if (!echo) {
                    this.channelName = null;
                    return;
                }
                const channel = echo.private(this.channelName).listen('.message.sent', (message) => this.receive(message));
                channel.listen('.messages.read', (event) => {
                    if (event.reader !== 'admin') {
                        return;
                    }
                    const readAt = new Date().toISOString();
                    this.messages.forEach((message) => {
                        if (message.sender === 'user' && message.id <= event.up_to && message.read_at === null) {
                            message.read_at = readAt;
                        }
                    });
                });
                typing = typingSignal(channel, 'user', (isTyping) => {
                    this.founderTyping = isTyping;
                    if (isTyping) {
                        this.scrollDown();
                    }
                });
                onReconnect(echo, () => this.started !== null && this.load());
            },

            /**
             * A message pushed over the channel. The thread takes it only once it has loaded,
             * so a first open still fetches everything. A founder reply the person cannot see
             * right now adds one to the icon's badge.
             */
            receive(message) {
                if (this.started !== null) {
                    this.append([message]);
                }
                if (message.sender !== 'admin') {
                    return;
                }
                typing?.stopShowing();
                if (this.open && document.visibilityState === 'visible') {
                    this.markRead();
                } else {
                    window.dispatchEvent(new CustomEvent('support-chat-unread'));
                }
            },

            /**
             * Picture links last an hour. A thread older than 50 minutes is fetched again
             * from the start, so no picture ever shows broken.
             */
            refreshIfStale() {
                if (this.loadedAt === null || Date.now() - this.loadedAt < 50 * 60 * 1000) {
                    return;
                }
                this.messages = [];
                this.loadedAt = null;
                if (this.open) {
                    this.load();
                }
            },

            addPictures(event) {
                const chosen = Array.from(event.target.files ?? []);
                event.target.value = '';
                this.sendError = '';
                if (this.pending.length + chosen.length > maxPictures) {
                    this.sendError = this.labels.tooManyPictures;
                }
                chosen.slice(0, maxPictures - this.pending.length).forEach((file) => {
                    this.pending.push({ file, url: URL.createObjectURL(file) });
                });
            },

            removePicture(index) {
                URL.revokeObjectURL(this.pending[index].url);
                this.pending.splice(index, 1);
            },

            async load() {
                try {
                    const response = await request(`${urls.messages}?after=${this.lastId}`);
                    if (!response.ok) {
                        throw new Error(String(response.status));
                    }
                    const data = await response.json();
                    this.loadError = false;
                    if (this.loadedAt === null) {
                        this.loadedAt = Date.now();
                    }
                    this.started = data.started;
                    this.setFounderOnlineUntil(data.founder_online_until);
                    this.conversationId = data.conversation_id ?? null;
                    this.append(data.messages);
                    this.markRead();
                    this.subscribe();
                } catch {
                    this.loadError = true;
                }
            },

            append(newMessages) {
                const known = new Set(this.messages.map((message) => message.id));
                this.messages.push(...newMessages.filter((message) => !known.has(message.id)));
                this.scrollDown();
            },

            scrollDown() {
                this.$nextTick(() => {
                    this.$refs.thread.scrollTop = this.$refs.thread.scrollHeight;
                });
            },

            markRead() {
                if (!this.open || document.visibilityState !== 'visible') {
                    return;
                }
                const unread = this.messages.filter((message) => message.sender === 'admin' && message.read_at === null);
                if (unread.length === 0) {
                    return;
                }
                const upTo = unread[unread.length - 1].id;
                unread.forEach((message) => {
                    message.read_at = new Date().toISOString();
                });
                request(urls.read, { method: 'POST', body: JSON.stringify({ up_to: upTo }) })
                    .then((response) => {
                        if (response.ok) {
                            window.dispatchEvent(new CustomEvent('support-chat-read'));
                        }
                    })
                    .catch(() => {});
            },

            /**
             * Enter sends on a keyboard; Shift+Enter, and Enter on a touch screen, add a line.
             */
            sendOnEnter(event) {
                if (event.shiftKey || event.isComposing || window.matchMedia('(pointer: coarse)').matches) {
                    return;
                }
                event.preventDefault();
                this.send();
            },

            async send() {
                const body = this.body.trim();
                if (!this.canSend) {
                    return;
                }
                this.sending = true;
                this.sendError = '';
                this.emailError = '';

                const starting = this.needsEmail;
                let payload;
                if (this.pending.length > 0) {
                    payload = new FormData();
                    payload.append('body', body);
                    payload.append('page', window.location.pathname);
                    this.pending.forEach((picture) => payload.append('images[]', picture.file));
                } else {
                    payload = JSON.stringify(starting
                        ? { body, email: this.email, website: this.website, page: window.location.pathname }
                        : { body, page: window.location.pathname });
                }

                try {
                    const response = await request(starting ? urls.guestStart : urls.send, {
                        method: 'POST',
                        body: payload,
                    });
                    const data = await response.json().catch(() => ({}));
                    if (response.status === 422 && data.errors) {
                        this.emailError = data.errors.email?.[0] ?? '';
                        const pictureError = Object.entries(data.errors).find(([field]) => field.startsWith('images'))?.[1]?.[0];
                        this.sendError = data.errors.body?.[0] ?? pictureError ?? (this.emailError ? '' : this.labels.sendFailed);
                        return;
                    }
                    if (!response.ok) {
                        this.sendError = data.message && response.status === 429 ? data.message : this.labels.sendFailed;
                        return;
                    }
                    this.body = '';
                    this.$nextTick(() => this.grow());
                    this.pending.forEach((picture) => URL.revokeObjectURL(picture.url));
                    this.pending = [];
                    typing?.sent();
                    await this.load();
                } catch {
                    this.sendError = this.labels.sendFailed;
                } finally {
                    this.sending = false;
                }
            },

            typed() {
                this.grow();
                typing?.typed();
            },

            grow() {
                this.tall = growTextarea(this.$refs.input);
            },
        };
    });
}

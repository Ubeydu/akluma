{{--
    The support chat panel (#771). Full screen on phones, a panel in the corner from sm up.
    It opens only when someone clicks a chat icon or a Get Help entry, which dispatch
    open-support-chat. Messages load when it opens and after each send; there is no polling.
--}}
@php
    $chatConversationId = auth()->check()
        ? auth()->user()->chatConversation?->id
        : app(\App\Services\GuestChatService::class)->conversation(request())?->id;
@endphp
<div x-data="supportChat(@js([
        'urls' => [
            'messages' => route('chat.messages.index'),
            'send' => route('chat.messages.store'),
            'guestStart' => route('chat.guest.start'),
            'read' => route('chat.read'),
        ],
        'isGuest' => auth()->guest(),
        'conversationId' => $chatConversationId,
        'reverb' => app(\App\Services\ChatBroadcastService::class)->echoSettings(),
        'maxLength' => \App\Http\Requests\SendChatMessageRequest::MAX_BODY_LENGTH,
        'maxPictures' => \App\Http\Requests\SendChatMessageRequest::MAX_IMAGES,
        'labels' => [
            'sendFailed' => __('chat.send_failed'),
            'loadFailed' => __('chat.load_failed'),
            'seen' => __('chat.seen'),
            'tooManyPictures' => __('chat.too_many_images', ['count' => \App\Http\Requests\SendChatMessageRequest::MAX_IMAGES]),
        ],
    ]))"
     @open-support-chat.window="show()"
     @keydown.escape.window="open && hide()"
     x-show="open"
     x-cloak
     role="dialog"
     aria-modal="true"
     aria-labelledby="support-chat-title"
     class="fixed inset-0 z-50 flex flex-col bg-white sm:inset-auto sm:right-4 sm:bottom-4 sm:h-[36rem] sm:max-h-[calc(100vh-2rem)] sm:w-96 sm:overflow-hidden sm:rounded-xl sm:shadow-2xl sm:ring-1 sm:ring-gray-200">

    <header class="flex h-16 shrink-0 items-center justify-between border-b border-gray-100 ps-4 pe-2">
        <div class="flex items-center gap-3">
            <div class="flex size-9 items-center justify-center rounded-full bg-indigo-50 text-sm font-semibold text-indigo-700" aria-hidden="true">UK</div>
            <div class="flex flex-col">
                <span id="support-chat-title" class="text-base font-semibold text-gray-900">Ubeydullah</span>
                <span x-show="!founderOnline" class="text-xs text-gray-600">{{ __('chat.founder_role') }}</span>
                <span x-show="founderOnline" x-cloak class="flex items-center gap-1.5 text-xs text-gray-600">
                    <span class="size-2 rounded-full bg-green-600" aria-hidden="true"></span>{{ __('chat.online_now') }}
                </span>
            </div>
        </div>
        <button type="button"
                @click="hide()"
                aria-label="{{ __('chat.close') }}"
                class="inline-flex size-11 items-center justify-center rounded-md text-gray-600 hover:bg-gray-100 hover:text-gray-900 cursor-pointer">
            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                <path d="M6 6l12 12M18 6L6 18"/>
            </svg>
        </button>
    </header>

    <div x-show="!founderOnline" class="flex shrink-0 items-start gap-2.5 border-b border-gray-100 bg-gray-50 px-4 py-3">
        <svg class="mt-0.5 size-[18px] shrink-0 text-gray-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
        <p class="text-sm text-gray-700">{{ __('chat.away_banner') }}</p>
    </div>

    <main x-ref="thread" class="flex grow flex-col gap-3 overflow-y-auto bg-gray-50 px-4 py-5" aria-live="polite">
        <p x-show="founderOnline" x-cloak class="mx-auto max-w-xs text-center text-sm text-gray-600">{{ __('chat.intro_online') }}</p>

        <p x-show="loadError" x-text="labels.loadFailed" class="text-center text-sm text-red-700"></p>

        <template x-for="item in items" :key="item.key">
            <div class="flex flex-col">
                <span x-show="item.day" x-text="item.day" class="self-center pb-2 text-xs text-gray-500"></span>
                <div :class="item.message.sender === 'user' ? 'items-end self-end' : 'items-start self-start'"
                     class="flex max-w-[80%] flex-col gap-1">
                    <x-chat-images message="item.message" />
                    <p x-show="item.message.body !== ''"
                       :class="item.message.sender === 'user'
                            ? 'rounded-2xl rounded-br-sm bg-indigo-600 text-white'
                            : 'rounded-2xl rounded-bl-sm border border-gray-200 bg-white text-gray-900'"
                       class="whitespace-pre-line wrap-anywhere px-3.5 py-2.5 text-[15px] leading-snug"
                       x-text="item.message.body"></p>
                    <span x-text="item.message.id === seenId ? item.time + ' · ' + labels.seen : item.time" class="text-xs text-gray-500"></span>
                </div>
            </div>
        </template>

        <div x-show="founderTyping" x-cloak class="flex items-center gap-2 self-start">
            <div class="rounded-2xl rounded-bl-sm border border-gray-200 bg-white px-3.5 py-3">
                    <span class="flex gap-1" aria-hidden="true">
                        <span class="size-1.5 animate-bounce rounded-full bg-gray-400"></span>
                        <span class="size-1.5 animate-bounce rounded-full bg-gray-400 [animation-delay:150ms]"></span>
                        <span class="size-1.5 animate-bounce rounded-full bg-gray-400 [animation-delay:300ms]"></span>
                    </span>
            </div>
            <span class="text-xs text-gray-500">{{ __('chat.founder_typing') }}</span>
        </div>
    </main>

    <form @submit.prevent="send()" class="shrink-0 border-t border-gray-100 bg-white px-2 pt-2 pb-6 sm:pb-2">
        {{-- A guest's first message needs an email, so the founder's reply can reach them. --}}
        <template x-if="needsEmail">
            <div class="flex flex-col gap-1.5 px-2 pb-3">
                <label for="support-chat-email" class="text-sm font-medium text-gray-700">{{ __('chat.email_label') }}</label>
                <input id="support-chat-email"
                       x-model="email"
                       type="email"
                       autocomplete="email"
                       required
                       placeholder="you@example.com"
                       aria-describedby="support-chat-email-hint"
                       class="h-11 rounded-lg border border-gray-300 px-3.5 text-base text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
                <p x-show="emailError" x-text="emailError" class="text-sm text-red-700" role="alert"></p>
                <p id="support-chat-email-hint" class="text-xs text-gray-600">{{ __('chat.email_hint') }}</p>
                {{-- Honeypot: hidden from people, so only a bot fills it. --}}
                <div class="absolute -left-[9999px]" aria-hidden="true">
                    <label>{{ __('chat.honeypot_label') }}
                        <input x-model="website" type="text" name="website" tabindex="-1" autocomplete="off">
                    </label>
                </div>
            </div>
        </template>
        <p x-show="sendError" x-text="sendError" class="px-2 pb-2 text-sm text-red-700" role="alert"></p>
        {{-- Pictures chosen but not sent yet. --}}
        <div x-show="pending.length" x-cloak class="flex gap-2 px-2 pb-2">
            <template x-for="(picture, pictureIndex) in pending" :key="picture.url">
                <div class="relative size-16 shrink-0">
                    <img :src="picture.url" alt="" class="size-full rounded-lg object-cover ring-1 ring-black/5">
                    <button type="button"
                            @click="removePicture(pictureIndex)"
                            aria-label="{{ __('chat.remove_picture') }}"
                            class="absolute -top-2 -right-2 inline-flex size-6 cursor-pointer items-center justify-center rounded-full bg-gray-900 text-white ring-2 ring-white">
                        <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                    </button>
                </div>
            </template>
        </div>
        <div class="flex items-end gap-2">
            @auth
                <input x-ref="files" type="file" multiple accept="{{ \App\Services\ImageUploadService::ACCEPT }}" class="hidden" @change="addPictures($event)">
                <button type="button"
                        @click="$refs.files.click()"
                        aria-label="{{ __('chat.attach') }}"
                        class="inline-flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 hover:text-gray-800">
                    <svg class="size-[22px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="M21 15l-3.1-3.1a2 2 0 0 0-2.8 0L6 21"/></svg>
                </button>
            @endauth
            <label class="flex grow">
                <span class="sr-only">{{ __('chat.message_label') }}</span>
                <textarea x-ref="input"
                          x-model="body"
                          @keydown.enter="sendOnEnter($event)"
                          @input="typed()"
                          rows="1"
                          :maxlength="maxLength"
                          placeholder="{{ __('chat.placeholder') }}"
                          :class="tall ? 'rounded-2xl' : 'rounded-3xl'"
                          class="max-h-32 min-h-11 w-full resize-none border border-gray-300 px-4 py-2.5 text-base text-gray-900 focus:border-indigo-500 focus:ring-indigo-500"></textarea>
            </label>
            <button type="submit"
                    :disabled="!canSend"
                    aria-label="{{ __('chat.send') }}"
                    class="inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50 cursor-pointer disabled:cursor-default">
                <svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M5 12h14M13 6l6 6-6 6"/>
                </svg>
            </button>
        </div>
    </form>
</div>

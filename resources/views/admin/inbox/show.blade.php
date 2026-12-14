<x-admin-layout flush>
    @section('title', 'Inbox')

    @php
        $timezone = auth()->user()->timezone ?? config('app.timezone');
        $previousDay = null;
        $images = app(\App\Services\ImageUploadService::class);
        $adminMessages = $active->messages->filter->isFromAdmin();
        $adminMessageIds = $adminMessages->pluck('id')->values();
        $seenId = $adminMessages->whereNotNull('read_at')->last()?->id;
    @endphp

    <div class="flex min-h-0 w-full">
        {{-- The list: beside the thread on a laptop, behind the back link on a phone. --}}
        <section x-data="inboxList(@js(['url' => route('admin.inbox.list', ['active' => $active->id])]))"
                 class="hidden w-80 shrink-0 overflow-y-auto border-r border-gray-200 lg:block dark:border-gray-800">
            @include('admin.inbox.partials.list')
        </section>

        <section x-data="inboxThread(@js([
                     'conversationId' => $active->id,
                     'messagesUrl' => route('admin.inbox.messages', $active),
                     'replyUrl' => route('admin.inbox.reply', $active),
                     'reverb' => $echoSettings,
                     'knownIds' => $active->messages->pluck('id'),
                     'adminIds' => $adminMessageIds,
                     'seenId' => $seenId,
                     'sendFailed' => 'The reply was not sent. Try again.',
                     'maxPictures' => \App\Http\Requests\SendChatMessageRequest::MAX_IMAGES,
                 ]))"
                 aria-label="Conversation with {{ $active->displayName() }}" class="flex min-w-0 grow flex-col">
            <header class="flex shrink-0 items-center gap-1 border-b border-gray-200 bg-white py-2 pe-4 ps-1 lg:hidden dark:border-gray-800 dark:bg-gray-900">
                <a href="{{ route('admin.inbox.index') }}" aria-label="Back to inbox"
                   class="flex size-11 items-center justify-center text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-100">
                    <svg class="size-[22px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
                </a>
                <div class="flex min-w-0 flex-col">
                    <span class="truncate text-base font-semibold text-gray-900 dark:text-white">{{ $active->displayName() }}</span>
                    <span class="text-xs text-gray-500 dark:text-gray-400">Writes in {{ $languageName }}</span>
                </div>
            </header>

            <details class="shrink-0 border-b border-gray-200 bg-white lg:hidden dark:border-gray-800 dark:bg-gray-900">
                <summary class="flex min-h-11 cursor-pointer items-center px-4 text-sm font-semibold text-gray-700 dark:text-gray-300">About this person</summary>
                <div class="px-4 pb-4">
                    @include('admin.inbox.partials.details')
                </div>
            </details>

            <div x-ref="thread" class="flex grow flex-col gap-3 overflow-y-auto px-4 py-5 lg:px-6" aria-live="polite">
                @foreach ($active->messages as $message)
                    @php
                        $sentAt = $message->created_at->copy()->timezone($timezone);
                        $day = $sentAt->isToday() ? 'Today' : $sentAt->format('j M Y');
                        $fromAdmin = $message->isFromAdmin();
                    @endphp
                    @if ($day !== $previousDay)
                        <span class="self-center text-xs text-gray-500 dark:text-gray-400">{{ $day }}</span>
                        @php $previousDay = $day; @endphp
                    @endif
                    <div @class(['flex max-w-[80%] flex-col gap-1 lg:max-w-md', 'items-end self-end' => $fromAdmin, 'items-start self-start' => ! $fromAdmin])>
                        @if ($message->images->isNotEmpty() || $message->images_removed > 0)
                            @php
                                $imageUrls = $message->images->map(fn ($image) => $images->url($image->path))->values();
                                $tiles = $imageUrls->count() + $message->images_removed;
                            @endphp
                            <div @class(['w-56 max-w-full', 'grid grid-cols-2 gap-1.5' => $tiles > 1, 'flex' => $tiles === 1])>
                                @foreach ($imageUrls as $imageIndex => $imageUrl)
                                    <button type="button"
                                            @click="$dispatch('open-image-viewer', { urls: @js($imageUrls), index: {{ $imageIndex }} })"
                                            aria-label="Open picture"
                                            class="block aspect-square w-full cursor-zoom-in overflow-hidden rounded-xl bg-gray-100 ring-1 ring-black/5 focus:outline-hidden focus-visible:ring-2 focus-visible:ring-violet-500 dark:bg-gray-800">
                                        <img src="{{ $imageUrl }}" alt="" loading="lazy" class="size-full object-cover">
                                    </button>
                                @endforeach
                                @for ($removed = 0; $removed < $message->images_removed; $removed++)
                                    <div class="flex aspect-square w-full items-center justify-center rounded-xl bg-gray-100 p-2 text-center text-xs text-gray-500 ring-1 ring-black/5 dark:bg-gray-800 dark:text-gray-400">Image removed after 90 days</div>
                                @endfor
                            </div>
                        @endif
                        @if ($message->body !== '')
                        <p @class([
                            'whitespace-pre-line wrap-anywhere px-3.5 py-2.5 text-[15px] leading-snug',
                            'rounded-2xl rounded-br-sm bg-violet-600 text-white' => $fromAdmin,
                            'rounded-2xl rounded-bl-sm bg-white text-gray-900 ring-1 ring-gray-200 dark:bg-gray-800 dark:text-gray-100 dark:ring-0' => ! $fromAdmin,
                        ])>{{ $message->body }}</p>
                        @endif
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ $sentAt->format('H:i') }}@if ($fromAdmin)<span x-show="seenId === {{ $message->id }}" @if ($seenId !== $message->id) style="display: none;" @endif> · Seen</span>@endif</span>
                    </div>
                @endforeach

                {{-- Messages that arrived or were sent after the page loaded. --}}
                @if ($previousDay !== 'Today')
                    <span x-show="incoming.length > 0" x-cloak class="self-center text-xs text-gray-500 dark:text-gray-400">Today</span>
                @endif
                <template x-for="message in incoming" :key="message.id">
                    <div :class="message.sender === 'admin' ? 'items-end self-end' : 'items-start self-start'"
                         class="flex max-w-[80%] flex-col gap-1 lg:max-w-md">
                        <x-chat-images message="message" />
                        <p x-show="message.body !== ''"
                           :class="message.sender === 'admin'
                                ? 'rounded-2xl rounded-br-sm bg-violet-600 text-white'
                                : 'rounded-2xl rounded-bl-sm bg-white text-gray-900 ring-1 ring-gray-200 dark:bg-gray-800 dark:text-gray-100 dark:ring-0'"
                           class="whitespace-pre-line wrap-anywhere px-3.5 py-2.5 text-[15px] leading-snug"
                           x-text="message.body"></p>
                        <span class="text-xs text-gray-500 dark:text-gray-400" x-text="message.id === seenId ? time(message) + ' · Seen' : time(message)"></span>
                    </div>
                </template>

                <div x-show="personTyping" x-cloak class="flex items-center gap-2 self-start">
                    <div class="rounded-2xl rounded-bl-sm bg-white px-3.5 py-3 ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-0">
                    <span class="flex gap-1" aria-hidden="true">
                        <span class="size-1.5 animate-bounce rounded-full bg-gray-400"></span>
                        <span class="size-1.5 animate-bounce rounded-full bg-gray-400 [animation-delay:150ms]"></span>
                        <span class="size-1.5 animate-bounce rounded-full bg-gray-400 [animation-delay:300ms]"></span>
                    </span>
                    </div>
                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ $active->isGuest() ? 'Guest' : $active->user->name }} is typing</span>
                </div>
            </div>

            <form method="POST" action="{{ route('admin.inbox.reply', $active) }}" enctype="multipart/form-data"
                  @submit.prevent="reply()"
                  class="shrink-0 border-t border-gray-200 bg-white px-3 pt-3 pb-6 lg:px-4 lg:pb-3 dark:border-gray-800 dark:bg-gray-900">
                @csrf
                @error('body')
                    <p class="pb-2 text-sm text-red-700 dark:text-red-400" role="alert">{{ $message }}</p>
                @enderror
                <p x-show="error" x-text="error" x-cloak class="pb-2 text-sm text-red-700 dark:text-red-400" role="alert"></p>
                {{-- Pictures chosen but not sent yet. --}}
                <div x-show="pending.length" x-cloak class="flex gap-2 pb-2">
                    <template x-for="(picture, pictureIndex) in pending" :key="picture.url">
                        <div class="relative size-16 shrink-0">
                            <img :src="picture.url" alt="" class="size-full rounded-lg object-cover ring-1 ring-black/5">
                            <button type="button"
                                    @click="removePicture(pictureIndex)"
                                    aria-label="Remove picture"
                                    class="absolute -top-2 -right-2 inline-flex size-6 cursor-pointer items-center justify-center rounded-full bg-gray-900 text-white ring-2 ring-white dark:ring-gray-900">
                                <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                            </button>
                        </div>
                    </template>
                </div>
                <div class="flex items-center gap-2">
                    <input x-ref="files" type="file" name="images[]" multiple accept="{{ \App\Services\ImageUploadService::ACCEPT }}" class="hidden" @change="addPictures($event)">
                    <button type="button"
                            @click="$refs.files.click()"
                            aria-label="Add pictures"
                            class="inline-flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-gray-800 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-gray-100">
                        <svg class="size-[22px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="M21 15l-3.1-3.1a2 2 0 0 0-2.8 0L6 21"/></svg>
                    </button>
                    <label class="flex grow">
                        <span class="sr-only">Reply</span>
                        <textarea name="body" rows="2"
                                  x-ref="reply"
                                  x-model="body"
                                  @input="typed()"
                                  maxlength="{{ \App\Http\Requests\SendChatMessageRequest::MAX_BODY_LENGTH }}"
                                  placeholder="Reply in {{ $languageName }}"
                                  @keydown.meta.enter.prevent="reply()"
                                  @keydown.ctrl.enter.prevent="reply()"
                                  class="max-h-64 min-h-11 w-full resize-none rounded-xl border border-gray-300 bg-white px-3.5 py-2.5 text-base text-gray-900 focus:border-violet-500 focus:ring-violet-500 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100">{{ old('body') }}</textarea>
                    </label>
                    <button type="submit"
                            :disabled="sending || (body.trim() === '' && pending.length === 0)"
                            class="h-11 shrink-0 cursor-pointer rounded-lg bg-violet-600 px-4 text-sm font-semibold text-white hover:bg-violet-700 disabled:opacity-50">
                        Send
                    </button>
                </div>
                {{-- Enter adds a line here, so a half-written reply never goes out by accident. --}}
                <p class="pt-1.5 text-xs text-gray-500 pointer-coarse:hidden dark:text-gray-400"
                   x-text="(/Mac|iPhone|iPad/.test(navigator.platform) ? 'Cmd' : 'Ctrl') + '+Enter to send'">Ctrl+Enter to send</p>
            </form>
        </section>

        <aside aria-label="About this person" class="hidden w-64 shrink-0 flex-col gap-4 overflow-y-auto border-l border-gray-200 p-5 lg:flex dark:border-gray-800">
            <div class="flex flex-col gap-0.5">
                <span class="break-words text-base font-semibold text-gray-900 dark:text-white">{{ $active->displayName() }}</span>
                <span class="text-sm text-gray-500 dark:text-gray-400">Writes in {{ $languageName }}</span>
            </div>
            @include('admin.inbox.partials.details')
        </aside>
    </div>
</x-admin-layout>

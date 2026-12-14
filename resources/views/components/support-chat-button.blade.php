{{--
    The header icon that opens the support chat (#771). It never opens the chat by itself.
    The count of unread founder replies comes from the page render, goes up live when a
    reply arrives while the panel is closed, and drops to zero when the panel marks them read.
--}}
<button type="button"
        x-data="{
            unread: {{ $unreadCount }},
            label: @js(__('chat.open_label')),
            one: @js(trans_choice('chat.unread_replies', 1)),
            many: @js(trans_choice('chat.unread_replies', 2, ['count' => '__COUNT__'])),
            get fullLabel() {
                if (this.unread === 0) return this.label;
                return this.label + ', ' + (this.unread === 1 ? this.one : this.many.replace('__COUNT__', this.unread));
            },
        }"
        @support-chat-unread.window="unread++"
        @support-chat-read.window="unread = 0"
        @click="$dispatch('open-support-chat')"
        aria-label="{{ __('chat.open_label') }}"
        :aria-label="fullLabel"
        {{ $attributes->merge(['class' => 'relative inline-flex size-11 items-center justify-center rounded-md text-gray-500 hover:text-gray-900 hover:bg-gray-100 focus:outline-hidden focus-visible:ring-2 focus-visible:ring-indigo-500 transition duration-150 ease-in-out cursor-pointer']) }}>
    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>
    </svg>
    <span x-show="unread > 0"
          x-text="unread"
          @if ($unreadCount === 0) style="display: none;" @endif
          aria-hidden="true"
          class="absolute top-1.5 right-1.5 flex min-w-4 h-4 items-center justify-center rounded-full bg-indigo-600 px-1 text-[10px] font-semibold leading-none text-white">{{ $unreadCount }}</span>
</button>

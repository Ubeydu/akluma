{{-- The in-page picture viewer (#771), see resources/js/image-viewer.js. One per page. --}}
<div x-data="imageViewer"
     x-show="open"
     x-cloak
     x-transition.opacity.duration.150ms
     @keydown.window.capture="keydown($event)"
     @pointerdown="swipeStart($event)"
     @pointerup="swipeEnd($event)"
     @click.self="close()"
     role="dialog"
     aria-modal="true"
     aria-label="{{ __('chat.viewer_label') }}"
     class="fixed inset-0 z-[60] flex items-center justify-center bg-black/85 p-4 select-none sm:p-10">

    <img :src="current"
         alt=""
         draggable="false"
         class="pointer-events-auto max-h-full max-w-full rounded-lg object-contain shadow-2xl">

    <button type="button"
            x-ref="close"
            @click="close()"
            aria-label="{{ __('chat.viewer_close') }}"
            class="absolute top-3 right-3 inline-flex size-11 cursor-pointer items-center justify-center rounded-full bg-black/40 text-white hover:bg-black/60 focus:outline-hidden focus-visible:ring-2 focus-visible:ring-white">
        <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
    </button>

    <template x-if="several">
        <div>
            <button type="button"
                    @click.stop="previous()"
                    aria-label="{{ __('chat.viewer_previous') }}"
                    class="absolute top-1/2 left-3 inline-flex size-11 -translate-y-1/2 cursor-pointer items-center justify-center rounded-full bg-black/40 text-white hover:bg-black/60 focus:outline-hidden focus-visible:ring-2 focus-visible:ring-white">
                <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
            </button>
            <button type="button"
                    @click.stop="next()"
                    aria-label="{{ __('chat.viewer_next') }}"
                    class="absolute top-1/2 right-3 inline-flex size-11 -translate-y-1/2 cursor-pointer items-center justify-center rounded-full bg-black/40 text-white hover:bg-black/60 focus:outline-hidden focus-visible:ring-2 focus-visible:ring-white">
                <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg>
            </button>
            <p class="absolute bottom-4 left-1/2 -translate-x-1/2 rounded-full bg-black/50 px-3 py-1 text-sm text-white" aria-live="polite"
               x-text="(index + 1) + ' / ' + urls.length"></p>
        </div>
    </template>
</div>

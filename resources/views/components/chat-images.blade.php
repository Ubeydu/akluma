@props(['message'])
{{--
    The pictures of a chat message rendered by Alpine (#771). Each opens in the in-page
    viewer, never in a new tab. $message is the Alpine expression for the message.
--}}
<template x-if="({{ $message }}.images?.length ?? 0) + ({{ $message }}.images_removed ?? 0) > 0">
    <div :class="({{ $message }}.images?.length ?? 0) + ({{ $message }}.images_removed ?? 0) > 1 ? 'grid grid-cols-2 gap-1.5' : 'flex'" class="w-56 max-w-full">
        <template x-for="(image, imageIndex) in {{ $message }}.images" :key="image.id">
            <button type="button"
                    @click="$dispatch('open-image-viewer', { urls: {{ $message }}.images.map((each) => each.url), index: imageIndex })"
                    aria-label="{{ __('chat.open_picture') }}"
                    class="block aspect-square w-full cursor-zoom-in overflow-hidden rounded-xl bg-gray-100 ring-1 ring-black/5 focus:outline-hidden focus-visible:ring-2 focus-visible:ring-indigo-500">
                <img :src="image.url" alt="" class="size-full object-cover">
            </button>
        </template>
        {{-- Pictures deleted after 90 days leave a placeholder each. --}}
        <template x-for="removed in ({{ $message }}.images_removed ?? 0)" :key="'removed-' + removed">
            <div class="flex aspect-square w-full items-center justify-center rounded-xl bg-gray-100 p-2 text-center text-xs text-gray-500 ring-1 ring-black/5 dark:bg-gray-800 dark:text-gray-400">
                {{ __('chat.image_removed') }}
            </div>
        </template>
    </div>
</template>

@props(['detail', 'boxClass' => 'border-blue-200 bg-white', 'sentenceInside' => false])

{{-- A spread in one sentence, with the new amounts behind a link (#1048). `detail` names an Alpine
     expression holding what ScheduledSavingSkipService::spreadDetail() returns, so the Skip dialog
     and the forecast strip's Spread dialog show the same thing. The rows use border-t, not
     divide-y, because the <template> tags count as children and would leave a stray last line.
     With `sentence-inside` the sentence opens the box and no longer stands above the link, as
     the money dialogs' plan choices show it (#1105), where a result line already sits there. --}}
<template x-if="{{ $detail }}">
    <div x-data="{ amountsOpen: false }" class="flex flex-col items-start gap-1 text-left">
        @unless($sentenceInside)
            <span class="text-sm text-gray-600" x-text="{{ $detail }}.sentence"></span>
        @endunless

        <button type="button"
                @click="amountsOpen = !amountsOpen"
                :aria-expanded="amountsOpen.toString()"
                class="inline-flex min-h-11 cursor-pointer items-center gap-1 text-sm font-semibold text-blue-700">
            <span class="underline" x-text="amountsOpen ? {{ $detail }}.hide : {{ $detail }}.show"></span>
            <svg class="h-4 w-4 transition-transform" :class="{ 'rotate-180': amountsOpen }" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M19 9l-7 7-7-7" /></svg>
        </button>

        <div x-show="amountsOpen" x-cloak class="spread-amounts-box mb-2 w-full rounded-lg border px-3 text-sm {{ $boxClass }}">
            @if($sentenceInside)
                <p class="pt-2 text-gray-600" x-text="{{ $detail }}.sentence"></p>
            @endif
            <p class="py-2 text-gray-600" x-text="{{ $detail }}.from"></p>

            <template x-for="group in {{ $detail }}.groups">
                <div class="border-t border-gray-200 py-2">
                    <p class="font-semibold text-gray-900" x-text="group.label"></p>
                    <div class="flex justify-between gap-3 text-gray-500">
                        <span>{{ __('skip_amounts_now') }}</span>
                        <span class="whitespace-nowrap text-right" x-text="group.now"></span>
                    </div>
                    <div class="flex justify-between gap-3 font-semibold text-gray-900">
                        <span>{{ __('skip_amounts_new') }}</span>
                        <span class="whitespace-nowrap text-right" x-text="group.new"></span>
                    </div>
                </div>
            </template>

            <template x-if="{{ $detail }}.more">
                <p class="border-t border-gray-200 py-2 text-gray-600" x-text="{{ $detail }}.more"></p>
            </template>
        </div>
    </div>
</template>

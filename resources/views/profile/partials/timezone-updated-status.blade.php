{{--
    The confirmation after a time zone save (#495). It stays until the user closes it,
    because the change moves every reminder and the user should not miss it.
--}}
@if (session('status') === 'timezone-updated')
    @php
        $newTimezone = \App\Helpers\TimezoneHelper::pickerOption(auth()->user()->timezone ?: 'UTC');
    @endphp

    <div x-data="{ show: true }" x-show="show" role="status" class="flex items-start gap-2 rounded-lg border border-green-200 bg-green-50 py-1 ps-4 pe-1">
        <p class="flex-1 py-2 text-sm text-green-900">
            {{ __('timezone_updated', ['zone' => $newTimezone['city'].' ('.$newTimezone['offset'].')', 'city' => $newTimezone['city']]) }}
        </p>
        <button type="button" @click="show = false" aria-label="{{ __('Close') }}" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-md text-green-800 hover:bg-green-100 cursor-pointer">
            <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                <path d="M5 5l10 10M15 5L5 15"/>
            </svg>
        </button>
    </div>
@endif

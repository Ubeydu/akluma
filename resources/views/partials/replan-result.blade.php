{{--
    The message after "Change Your Plan" stored a plan (#573): a heading, chips, a sentence and
    a link to the schedule, where the one-line flash had "recalculated successfully". The
    write flashes it to the session as replan_result (ReplanPresenter::result()), so it shows
    once, on the page load that follows. After a completion it holds the heading alone.
--}}
@if($replanResult = session('replan_result'))
    <div x-data="{ shown: true }"
         x-show="shown"
         role="status"
         class="mb-[18px] flex items-start gap-3 rounded-lg border border-green-300 bg-green-100 py-3.5 pl-4 pr-3.5">
        <div class="flex min-w-0 flex-1 flex-col gap-2">
            <span class="text-[15px] font-semibold leading-[1.4] text-green-900">{{ $replanResult['heading'] }}</span>

            @if($replanResult['chips'] !== [])
                <div class="flex flex-wrap gap-2">
                    @foreach($replanResult['chips'] as $replanChip)
                        <span class="rounded-full border border-green-300 bg-white px-2.5 py-0.5 text-[13px] font-medium text-green-900">{{ $replanChip }}</span>
                    @endforeach
                </div>
            @endif

            @if($replanResult['text'])
                <span class="text-sm leading-[1.45] text-green-800">{{ $replanResult['text'] }}</span>
            @endif

            @if($replanResult['link'])
                <a href="#schedule-container" class="w-fit py-1.5 text-sm font-semibold text-green-800 underline hover:text-green-900">{{ $replanResult['link'] }}</a>
            @endif
        </div>

        <button type="button"
                class="-mr-2.5 -mt-2.5 flex size-11 shrink-0 items-center justify-center cursor-pointer text-green-800 hover:text-green-900"
                aria-label="{{ __('Close') }}"
                @click="shown = false">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" class="size-[18px]" aria-hidden="true">
                <path d="M6 6l12 12M18 6L6 18" />
            </svg>
        </button>
    </div>
@endif

{{--
    Scheduled piggy banks whose first saving has not come due yet. Purely informational,
    so it carries no warning colour: this user has nothing to do until the date arrives.
--}}
<div class="bg-white overflow-hidden shadow-xs rounded-lg border-l-4 border-gray-300">
    <div class="p-5">
        <h3 class="text-md font-bold text-gray-900 mb-3">{{ __('dashboard_waiting_title') }}</h3>

        <div class="space-y-3">
            @foreach($waitingToBegin['rows'] as $row)
                <a href="{{ localizedRoute('localized.piggy-banks.show', ['piggy_id' => $row['piggy_bank_id']]) }}"
                   class="flex items-center justify-between pb-3 border-b last:border-b-0 last:pb-0 hover:bg-gray-100 active:bg-gray-100 transition-colors text-current hover:no-underline">
                    {{--
                        Flex behaviour declared explicitly and the name clamped, for the
                        reasons written out in dashboard-gone-quiet.blade.php.
                    --}}
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-gray-900 line-clamp-2"><x-piggy-bank-type-badge type="scheduled" :icon-only="true" class="mr-1 align-text-bottom" />{{ $row['piggy_bank_name'] }}</p>
                    </div>
                    <div class="text-sm text-right shrink-0 ml-3 max-w-[50%]">
                        <p class="text-xs text-gray-500">{{ __('dashboard_waiting_first_saving') }}</p>
                        <p class="text-gray-900">{{ $row['first_saving_date']->translatedFormat('d F Y') }}</p>
                    </div>
                    <svg xmlns="http://www.w3.org/2000/svg"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke-width="2"
                        stroke="currentColor"
                        class="w-5 h-5 text-gray-400 shrink-0 ml-2"
                        aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 4.5l7.5 7.5-7.5 7.5" />
                    </svg>
                </a>
            @endforeach
        </div>

        @include('partials.dashboard-list-overflow', ['more' => $waitingToBegin['more']])
    </div>
</div>

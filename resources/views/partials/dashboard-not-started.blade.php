{{--
    Classic piggy banks that have never held money, a month or more after being created, or,
    with a savings reminder, once two reminder dates have passed (#794). Worded as an invitation, and styled without a warning colour, because nothing has gone
    wrong here.
--}}
<div class="bg-white overflow-hidden shadow-xs rounded-lg border-l-4 border-indigo-300">
    <div class="p-5">
        <h3 class="text-md font-bold text-gray-900 mb-3">{{ __('dashboard_not_started_title') }}</h3>

        <div class="space-y-3">
            @foreach($notStarted['rows'] as $row)
                <a href="{{ localizedRoute('localized.piggy-banks.show', ['piggy_id' => $row['piggy_bank_id']]) }}"
                   class="flex items-center justify-between pb-3 border-b last:border-b-0 last:pb-0 hover:bg-gray-100 active:bg-gray-100 transition-colors text-current hover:no-underline">
                    {{--
                        No date here on purpose. The creation date was the least
                        actionable of the four and the hardest to read a meaning into,
                        so this card carries an invitation and nothing else.
                    --}}
                    {{--
                        Flex behaviour declared explicitly and the name clamped, for the
                        reasons written out in dashboard-gone-quiet.blade.php.
                    --}}
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-gray-900 line-clamp-2"><x-piggy-bank-type-badge type="classic" :icon-only="true" class="mr-1 align-text-bottom" />@if($row['shared'] ?? false)<x-piggy-bank-shared-badge :icon-only="true" class="mr-1 align-text-bottom" />@endif{{ $row['piggy_bank_name'] }}</p>
                        <p class="text-sm text-gray-500">{{ __('dashboard_not_started_hint') }}</p>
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

        @include('partials.dashboard-list-overflow', ['more' => $notStarted['more']])
    </div>
</div>

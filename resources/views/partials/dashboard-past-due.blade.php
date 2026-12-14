@php use App\Helpers\MoneyFormatHelper; @endphp

{{--
    Past-due savings, one row per piggy bank rather than one per saving, so a piggy bank on
    a frequent schedule cannot crowd the others out of the list.

    Reports only: marking a saving touches the schedule, the balance and the piggy bank
    status, so the only entry point into that logic stays the piggy bank page. Each row
    deep-links to the schedule table there, where every overdue saving is listed
    individually.
--}}
<div class="bg-white overflow-hidden shadow-xs rounded-lg border-l-4 border-orange-400">
    <div class="p-5">
        <h3 class="text-md font-bold text-gray-900 mb-3">{{ __('dashboard_past_due_title') }}</h3>

        <div class="space-y-3">
            @foreach($pastDue['rows'] as $row)
                <a href="{{ localizedRoute('localized.piggy-banks.show', ['piggy_id' => $row['piggy_bank_id']]) }}#schedule-container"
                   class="flex items-center justify-between pb-3 border-b last:border-b-0 last:pb-0 hover:bg-gray-100 active:bg-gray-100 transition-colors text-current hover:no-underline">
                    {{--
                        Flex behaviour declared explicitly and the name clamped, for the
                        reasons written out in dashboard-gone-quiet.blade.php.
                    --}}
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-gray-900 line-clamp-2"><x-piggy-bank-type-badge type="scheduled" :icon-only="true" class="mr-1 align-text-bottom" />{{ $row['piggy_bank_name'] }}</p>
                        <p class="text-sm text-gray-500">{{ MoneyFormatHelper::format($row['overdue_total'], $row['currency']) }}</p>
                    </div>
                    <div class="text-sm text-right shrink-0 ml-3 max-w-[50%]">
                        <p class="text-xs text-gray-500">{{ __('dashboard_past_due_count', ['count' => $row['overdue_count']]) }}</p>
                        <p class="text-orange-800">{{ __('dashboard_past_due_since', ['date' => $row['oldest_overdue_date']->translatedFormat('d F Y')]) }}</p>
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

        @include('partials.dashboard-list-overflow', ['more' => $pastDue['more']])
    </div>
</div>

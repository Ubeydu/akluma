@php use App\Helpers\MoneyFormatHelper; @endphp

{{--
    The next few savings still to come, and the next reminder date of each classic piggy bank
    with a savings reminder (#794). The row's type picks the icon and the anchor: a scheduled
    row scrolls to the schedule, and a classic row opens the page at the top (owner, 2026-10-13).

    The relative line above each date is built from three separate strings rather than one
    with a count, so no sentence ever has to read "1 days left". Today and tomorrow get
    their own words, and the counted form is only ever used from two days out, which is
    plural in all three locales.
--}}
<div class="bg-white overflow-hidden shadow-xs rounded-lg">
    <div class="p-5">
        <div class="space-y-3">
            @foreach($upcomingSavings['rows'] as $row)
                <a href="{{ localizedRoute('localized.piggy-banks.show', ['piggy_id' => $row['piggy_bank_id']]) }}{{ $row['type'] === 'scheduled' ? '#schedule-container' : '' }}"
                   class="flex items-center justify-between pb-3 border-b last:border-b-0 last:pb-0 hover:bg-gray-100 active:bg-gray-100 transition-colors text-current hover:no-underline">
                    {{--
                        Flex behaviour declared explicitly and the name clamped, for the
                        reasons written out in dashboard-gone-quiet.blade.php.
                    --}}
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-gray-900 line-clamp-2"><x-piggy-bank-type-badge :type="$row['type']" :icon-only="true" class="mr-1 align-text-bottom" />{{ $row['piggy_bank_name'] }}</p>
                        <p class="text-sm text-gray-500">{{ MoneyFormatHelper::format($row['amount'], $row['currency']) }}</p>
                    </div>
                    <div class="text-sm text-right shrink-0 ml-3 max-w-[50%]">
                        <p class="text-xs text-gray-500">
                            @if($row['days_until'] === 0)
                                {{ __('dashboard_upcoming_today') }}
                            @elseif($row['days_until'] === 1)
                                {{ __('dashboard_upcoming_tomorrow') }}
                            @else
                                {{ __('dashboard_upcoming_in_days', ['count' => $row['days_until']]) }}
                            @endif
                        </p>
                        <p class="text-gray-900">{{ $row['saving_date']->translatedFormat('d F Y') }}</p>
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

        @include('partials.dashboard-list-overflow', ['more' => $upcomingSavings['more']])
    </div>
</div>

{{--
    Classic piggy banks that held money once and have received nothing for a month, or, with a
    savings reminder, since the second most recent reminder date (#794).
--}}
<div class="bg-white overflow-hidden shadow-xs rounded-lg border-l-4 border-orange-400">
    <div class="p-5">
        <h3 class="text-md font-bold text-gray-900 mb-3">{{ __('dashboard_gone_quiet_title') }}</h3>

        <div class="space-y-3">
            @foreach($goneQuiet['rows'] as $row)
                <a href="{{ localizedRoute('localized.piggy-banks.show', ['piggy_id' => $row['piggy_bank_id']]) }}"
                   class="flex items-center justify-between pb-3 border-b last:border-b-0 last:pb-0 hover:bg-gray-100 active:bg-gray-100 transition-colors text-current hover:no-underline">
                    {{--
                        The three children declare their flex behaviour explicitly. Left
                        with none of it, both columns sized by content and both wrapped:
                        on a 360px screen the two-word hint on the right broke across
                        several lines and cost a whole row of height. min-w-0 lets the
                        name wrap instead, and shrink-0 pins the hint to one line, which
                        recovers more width than the chevron spends.
                    --}}
                    <div class="min-w-0 flex-1">
                        {{--
                            Clamped rather than left to wrap. With the hint column pinned,
                            a long name had about 165px of a 360px screen and broke into
                            five fragments, which is harder to read than the two lines it
                            managed before and made every row a different height. Two
                            lines identify the piggy bank, and the row it opens carries
                            the whole name.

                            The cap on the hint column is what keeps shrink-0 safe. Turkish
                            renders dashboard_past_due_since as a whole sentence, whose
                            max-content width exceeds the row, so a column that may never
                            shrink took the space and overflowed across the name. Capped,
                            it wraps inside its own half instead. The cap is a no-op for
                            the short labels the other rows carry.
                        --}}
                        <p class="font-medium text-gray-900 line-clamp-2"><x-piggy-bank-type-badge type="classic" :icon-only="true" class="mr-1 align-text-bottom" />@if($row['shared'] ?? false)<x-piggy-bank-shared-badge :icon-only="true" class="mr-1 align-text-bottom" />@endif{{ $row['piggy_bank_name'] }}</p>
                    </div>
                    <div class="text-sm text-right shrink-0 ml-3 max-w-[50%]">
                        <p class="text-xs text-gray-500">{{ __('dashboard_gone_quiet_hint') }}</p>
                        <p class="text-orange-800">{{ $row['last_movement_at']->translatedFormat('d F Y') }}</p>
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

        @include('partials.dashboard-list-overflow', ['more' => $goneQuiet['more']])
    </div>
</div>

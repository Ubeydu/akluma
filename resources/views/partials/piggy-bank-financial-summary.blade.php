<div
    id="financial-summary-container"
    data-financial-summary-url="{{ localizedRoute('localized.piggy-banks.financial-summary', ['piggy_id' => $piggyBank->id]) }}"
    x-data="{ showMoreDetails: false }"
>
    <div class="space-y-4">
        <!-- Always Visible: Original Goal -->
        <div>
            <h3 class="text-sm font-medium text-gray-500">{{ __('Original Goal') }}</h3>
            <p class="mt-1 text-base text-gray-900">{{ \App\Helpers\MoneyFormatHelper::format($piggyBank->original_goal, $piggyBank->currency) }}</p>
        </div>

        <!-- Always Visible: Current Projected Total (conditional) -->
        @if($piggyBank->uptodate_final_total && $piggyBank->uptodate_final_total != $piggyBank->final_total)
        <div>
            <h3 class="text-sm font-medium text-gray-500">{{ $piggyBank->goalLabel() }}</h3>
            <p class="mt-1 text-base text-indigo-700 font-semibold">{{ \App\Helpers\MoneyFormatHelper::format($piggyBank->uptodate_final_total, $piggyBank->currency) }}</p>
            @php
                $difference = $piggyBank->uptodate_final_total - $piggyBank->final_total;
                $isIncrease = $difference > 0;
            @endphp
            <p class="mt-1 text-xs text-gray-600">
                @if($isIncrease)
                    <span class="text-green-600">▲ {{ \App\Helpers\MoneyFormatHelper::format(abs($difference), $piggyBank->currency) }} {{ __('more than original') }}</span>
                @else
                    <span class="text-orange-600">▼ {{ \App\Helpers\MoneyFormatHelper::format(abs($difference), $piggyBank->currency) }} {{ __('less than original') }}</span>
                @endif
            </p>
        </div>
        @endif

        <!-- Always Visible: Total Money You Saved -->
        <div>
            <h3 class="text-sm font-medium text-gray-500">{{ __('Total Money You Saved') }}</h3>
            <p class="mt-1 text-base text-blue-900 font-semibold">
                {{ \App\Helpers\MoneyFormatHelper::format($piggyBank->balance, $piggyBank->currency) }}
            </p>
            {{-- Where the total comes from (#646). Shown only when two or more parts are non-zero, because one part alone repeats the total. --}}
            @php
                $savedBreakdown = $piggyBank->savedBreakdown();
                $savedBreakdownLines = array_filter([
                    __('Starting Amount') => $savedBreakdown['starting'],
                    __('saved_breakdown_plan') => $savedBreakdown['plan'],
                    __('saved_breakdown_manual') => $savedBreakdown['manual'],
                ], fn ($amount) => $amount != 0);
            @endphp
            @if(count($savedBreakdownLines) > 1)
                <ul id="saved-breakdown" class="mt-2 text-sm bg-gray-50 border border-gray-200 rounded-lg divide-y divide-gray-200">
                    @foreach($savedBreakdownLines as $savedBreakdownLabel => $savedBreakdownAmount)
                        <li class="flex justify-between gap-4 px-3 py-2">
                            <span class="min-w-0 text-gray-500">{{ $savedBreakdownLabel }}</span>
                            <span class="shrink-0 max-w-[65%] text-right text-gray-900 font-medium [overflow-wrap:anywhere]">{{ $savedBreakdownLabel === __('saved_breakdown_manual') && $savedBreakdownAmount > 0 ? '+ ' : '' }}{{ \App\Helpers\MoneyFormatHelper::format($savedBreakdownAmount, $piggyBank->currency) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        @php
            $statusMessage = null;
            if ($piggyBank->status === 'done') {
                if ($piggyBank->balance > $piggyBank->current_goal) {
                    $statusMessage = __('You saved more than your goal!');
                } elseif ($piggyBank->balance < $piggyBank->current_goal) {
                    $statusMessage = __('You saved less than your goal.');
                } else {
                    $statusMessage = __('You reached your goal!');
                }
            }
        @endphp
        @if($statusMessage)
            <div class="mt-2 text-sm text-indigo-600 font-semibold">{{ $statusMessage }}</div>
        @endif

        <!-- Always Visible: Remaining Amount -->
        <div>
            <h3 class="text-sm font-medium text-gray-500">{{ __('remaining_amount') }}</h3>
            <p id="remaining-amount-{{ $piggyBank->id }}"
               class="mt-1 text-base text-gray-900"
               data-currency="{{ $piggyBank->currency }}"
               data-decimals="{{ \App\Helpers\CurrencyHelper::decimalPlaces($piggyBank->currency) }}"
               data-locale="{{ app()->getLocale() }}">
                {{ \App\Helpers\MoneyFormatHelper::format($piggyBank->remaining_amount, $piggyBank->currency) }}
                @if($piggyBank->remaining_amount < 0)
                    <span class="ml-2 inline-block text-xs text-green-700 bg-green-50 px-2 py-1 rounded">
                        {{ __('extra_savings_note') }}
                    </span>
                @endif
            </p>
        </div>

        @php
            // The amount the saver chose per saving, never the last saving, which can be smaller
            // or folded larger (#1079). The projected date further down comes from finalSaving()
            // instead (#629).
            $periodicSavingAmount = $piggyBank->periodicSavingAmount();

            // Income share (#76): active and paused only, never for a daily schedule, and only
            // when there is a periodic amount to compare. Computed on every render from the
            // live income row, so this block survives the AJAX refresh with no extra state.
            $incomePercentageService = app(\App\Services\IncomePercentageService::class);
            $incomeShareLabel = null;
            $incomeShareText = null;
            $incomeShareWarning = null;

            if (in_array($piggyBank->status, ['active', 'paused'], true)
                && in_array($piggyBank->selected_frequency, \App\Services\IncomePercentageService::PERIODS, true)
                && $periodicSavingAmount !== null) {
                $incomeSharePercent = $incomePercentageService->shareFor(
                    auth()->user(),
                    $piggyBank->currency,
                    $piggyBank->selected_frequency,
                    $periodicSavingAmount
                );

                if ($incomeSharePercent === null) {
                    $incomeShareWarning = $incomePercentageService->missingIncomeWarning($piggyBank->currency, $piggyBank->selected_frequency);
                } else {
                    $incomeShareLabel = $incomePercentageService->shareLabel($piggyBank->selected_frequency);
                    $incomeShareText = $incomePercentageService->percentText($incomeSharePercent);
                }
            }
        @endphp

        @if($incomeShareText)
        <!-- Always Visible: Share of Income -->
        <div>
            <h3 class="text-sm font-medium text-gray-500">{{ $incomeShareLabel }}</h3>
            <p class="mt-1 text-base text-gray-900 font-semibold">{{ $incomeShareText }}</p>
        </div>
        @elseif($incomeShareWarning)
        <!-- Always Visible: Missing Income Hint (anchor built in PHP from a config key) -->
        <div class="bg-blue-50 p-4 rounded-lg border-l-4 border-blue-400">
            <p class="text-sm text-blue-700">{!! $incomeShareWarning !!}</p>
        </div>
        @endif

        <!-- Always Visible: Actual Completion Date (conditional for done) -->
        @php
            // Get the scheduled target completion date (projected)
            $projectedDate = optional($piggyBank->finalSaving())->saving_date;
        @endphp

        @if($piggyBank->status === 'done' && $piggyBank->actual_completed_at)
            <div>
                <h3 class="text-sm font-medium text-gray-500">{{ __('actual_completed_at_label') }}</h3>
                <p class="mt-1 text-base text-green-700 font-semibold">
                    {{ $piggyBank->actual_completed_at->timezone(auth()->user()->timezone ?: 'UTC')->translatedFormat('d F Y') }}
                </p>
            </div>
        @endif

        @if($piggyBank->status === 'cancelled' && $piggyBank->cancelled_at)
            <div>
                <h3 class="text-sm font-medium text-gray-500">{{ __('cancelled_at_label') }}</h3>
                <p class="mt-1 text-base text-gray-900 font-semibold">
                    {{ $piggyBank->cancelled_at->timezone(auth()->user()->timezone ?: 'UTC')->translatedFormat('d F Y') }}
                </p>
            </div>
        @endif

        <!-- Show More/Hide Details Toggle Button -->
        <div class="pt-2">
            <button
                type="button"
                @click="showMoreDetails = !showMoreDetails"
                class="w-full sm:w-auto inline-flex items-center justify-center px-4 py-2 text-sm font-medium rounded-md bg-white text-gray-700 hover:bg-gray-100 hover:text-gray-800 border border-gray-200 shadow-xs transition-colors duration-200 cursor-pointer"
            >
                <span x-text="showMoreDetails ? '{{ __('Hide Details') }}' : '{{ __('Show More') }}'"></span>
                <svg xmlns="http://www.w3.org/2000/svg"
                     class="h-4 w-4 ml-2 transition-transform"
                     :class="{ 'rotate-180': showMoreDetails }"
                     fill="none"
                     viewBox="0 0 24 24"
                     stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                </svg>
            </button>
        </div>

        <!-- Collapsible Details Section -->
        <div x-show="showMoreDetails"
             x-transition:enter="transition ease-out duration-200"
             x-transition:enter-start="opacity-0 transform scale-95"
             x-transition:enter-end="opacity-100 transform scale-100"
             x-transition:leave="transition ease-in duration-150"
             x-transition:leave-start="opacity-100 transform scale-100"
             x-transition:leave-end="opacity-0 transform scale-95"
             class="space-y-4 pt-2 border-t border-gray-200">
            <div>
                <h3 class="text-sm font-medium text-gray-500">{{ __('detail_first_entered_amount') }}</h3>
                <p class="mt-1 text-base text-gray-900">{{ \App\Helpers\MoneyFormatHelper::format($piggyBank->price, $piggyBank->currency) }}</p>
                {{-- Rounding explains the gap only while the saver has not changed the goal (#1139) --}}
                @if ($piggyBank->current_goal > (float) $piggyBank->price && $piggyBank->uptodate_final_total === null)
                    <p class="mt-1 text-xs text-gray-600">{{ __('detail_first_entered_amount_note') }}</p>
                @endif
            </div>

            <div>
                <h3 class="text-sm font-medium text-gray-500">{{ __('Starting Amount') }}</h3>
                <p class="mt-1 text-base text-gray-900">{{ \App\Helpers\MoneyFormatHelper::format($piggyBank->starting_amount, $piggyBank->currency) }}</p>
            </div>

            @if(! in_array($piggyBank->status, ['done', 'cancelled'], true))
            <div>
                @if($piggyBank->status === 'active' && $piggyBank->finalSavingDatePassed())
                    {{-- The date has passed, so a sentence about the last saving replaces the promise (#1040) --}}
                    <p class="text-base text-gray-900">{!! __('final_saving_was_due_on', ['date' => '<strong>'.e($projectedDate->translatedFormat('d F Y')).'</strong>']) !!}</p>
                @else
                    <h3 class="text-sm font-medium text-gray-500">{{ $piggyBank->status === 'paused' ? __('saving_goal_planned_date') : __('saving_goal_reach_date') }}</h3>
                    <p class="mt-1 text-base text-gray-900">
                        {{ $projectedDate ? $projectedDate->translatedFormat('d F Y') : '-' }}
                    </p>
                @endif
            </div>
            @endif

        </div>
    </div>
</div>

{{-- Forecast strip (#655): the top edge of #schedule-container, so both schedule reloads refresh it. --}}
@php
    $forecast = app(\App\Services\ScheduleForecastService::class)->forecast($piggyBank);
@endphp

@if($forecast)
    @php
        $forecastGap = \App\Helpers\MoneyFormatHelper::format((float) $forecast['gap'], $piggyBank->currency);
        $forecastEndTotal = \App\Helpers\MoneyFormatHelper::format((float) $forecast['endTotal'], $piggyBank->currency);
    @endphp

    @if($forecast['state'] === \App\Services\ScheduleForecastService::ON_TRACK)
        <div id="schedule-forecast" data-forecast-state="on_track" class="-mx-4 -mt-4 mb-4 flex items-start gap-2 rounded-t-lg border-b border-green-100 bg-green-50 px-4 py-2.5 text-sm text-green-800">
            <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-green-600" aria-hidden="true"></span>
            <span>{!! __('forecast_on_track', ['date' => '<strong>'.e($forecast['finalSaving']->saving_date->translatedFormat('d F Y')).'</strong>']) !!}</span>
        </div>
    @elseif($forecast['state'] === \App\Services\ScheduleForecastService::LATE)
        {{-- The plan adds up to the goal but its last date has passed (#1040). These two strings carry their own <strong>. --}}
        <div id="schedule-forecast" data-forecast-state="late" class="-mx-4 -mt-4 mb-4 flex items-start gap-2 rounded-t-lg border-b border-yellow-200 bg-yellow-50 px-4 py-2.5 text-sm text-yellow-800">
            <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-yellow-600" aria-hidden="true"></span>
            @if($forecast['overdueCount'] === 1)
                <span>{!! __('forecast_late_one') !!}</span>
            @else
                <span>{!! __('forecast_late_many', ['count' => $forecast['overdueCount']]) !!}</span>
            @endif
        </div>
    @elseif($forecast['state'] === \App\Services\ScheduleForecastService::AHEAD && $forecast['lowerDetail'] === null)
        {{-- Ahead with no lowering on offer (#1105): it would leave a saving under one unit, so the strip only states the surplus. --}}
        <div id="schedule-forecast" data-forecast-state="ahead" class="-mx-4 -mt-4 mb-4 flex items-start gap-2 rounded-t-lg border-b border-blue-100 bg-blue-50 px-4 py-2.5 text-sm text-blue-800">
            <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-blue-600" aria-hidden="true"></span>
            <span>{!! __('forecast_ahead', ['total' => '<strong>'.e($forecastEndTotal).'</strong>', 'amount' => '<strong>'.e($forecastGap).'</strong>']) !!}</span>
        </div>
    @elseif($forecast['state'] === \App\Services\ScheduleForecastService::AHEAD)
        {{-- Ahead, and the pending savings can be lowered to end at the goal (#1105): the strip opens like the behind one. --}}
        @php
            // The label counts only the savings that go down: a small saving's cut can be zero beside larger ones.
            $lowerCount = $forecast['lowerDetail']['count'];
            $lowerLabel = $lowerCount === 1
                ? __('forecast_lower_detail_one', ['amount' => $forecastGap])
                : __('forecast_lower_detail_total', ['count' => $lowerCount, 'amount' => $forecastGap]);
        @endphp
        <div id="schedule-forecast" data-forecast-state="ahead" x-data="{ open: false, showLowerDialog: false, lowerUrl: @js(localizedRoute('localized.piggy-banks.lower-savings', ['piggy_id' => $piggyBank->id])), lowerAmounts: @js($forecast['lowerDetail']) }" class="-mx-4 -mt-4 mb-4 rounded-t-lg border-b border-blue-100 bg-blue-50">
            <button type="button"
                    @click="open = !open"
                    :aria-expanded="open.toString()"
                    aria-controls="schedule-forecast-options"
                    class="flex min-h-11 w-full cursor-pointer items-start gap-2 px-4 py-2.5 text-left text-sm text-blue-800">
                <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-blue-600" aria-hidden="true"></span>
                <span class="flex flex-1 flex-col gap-1">
                    <span>{!! __('forecast_ahead', ['total' => '<strong>'.e($forecastEndTotal).'</strong>', 'amount' => '<strong>'.e($forecastGap).'</strong>']) !!}</span>
                    <span class="inline-flex items-center gap-1 font-semibold">
                        <span class="underline" x-text="open ? @js(__('forecast_hide')) : @js(__('forecast_see_options'))">{{ __('forecast_see_options') }}</span>
                        <svg class="h-4 w-4 transition-transform" :class="{ 'rotate-180': open }" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M19 9l-7 7-7-7" /></svg>
                    </span>
                </span>
            </button>
            <div id="schedule-forecast-options" x-show="open" x-cloak class="flex flex-col gap-2 px-3 pb-3">
                <button type="button"
                        @click="showLowerDialog = true"
                        class="schedule-forecast-lower-button flex min-h-14 w-full cursor-pointer items-center gap-3 rounded-lg border border-blue-200 bg-white p-3 text-left">
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-blue-100" aria-hidden="true">
                        <svg class="h-4 w-4 text-blue-800" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 16 16"><path d="M2 3h3v3h3v3h3v3h3" /></svg>
                    </span>
                    <span class="flex flex-col">
                        <span class="text-sm font-semibold text-gray-900">{{ __('forecast_lower') }}</span>
                        <span class="text-sm text-gray-600">{{ $lowerLabel }}</span>
                    </span>
                </button>
            </div>

            <template x-if="showLowerDialog">
                <x-confirmation-dialog show="showLowerDialog">
                    {{-- The same sentence and "new amounts" box as the Spread dialog, from
                         ScheduledSavingSkipService::lowerDetail(), so the page does no money arithmetic --}}
                    <x-slot:title>
                        <span class="block font-semibold text-gray-900">{{ __('forecast_lower_dialog_title') }}</span>
                        <span id="schedule-forecast-lower-amount" class="block whitespace-nowrap text-gray-600">{{ $forecastGap }}</span>
                    </x-slot>

                    <x-slot:content>
                        <div id="schedule-forecast-lower-rows" class="text-left">
                            <x-spread-amounts detail="lowerAmounts" box-class="border-gray-200 bg-gray-50" />
                            <p class="mt-2 text-sm text-gray-600">{{ __('skip_dialog_unchanged') }}</p>
                        </div>
                    </x-slot:content>

                    <x-slot:actions>
                        <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                            <x-danger-button
                                @click="showLowerDialog = false; performLowerSavings(lowerUrl, {{ $piggyBank->id }})"
                                class="w-[200px] sm:w-auto justify-center sm:justify-start"
                            >
                                {{ __('Yes, proceed') }}
                            </x-danger-button>

                            <x-secondary-button
                                @click="showLowerDialog = false"
                                class="w-[200px] sm:w-auto justify-center sm:justify-start"
                            >
                                {{ __('No, cancel') }}
                            </x-secondary-button>
                        </div>
                    </x-slot:actions>
                </x-confirmation-dialog>
            </template>
        </div>
    @else
        @php
            // The label names the total and counts only the savings that go up: a share can be
            // zero when the shortfall has fewer whole units than there are savings to spread it over.
            $spreadCount = $forecast['notYetDueCount'];
            $changingCount = count(array_filter($forecast['spreadShares']));
            if ($spreadCount === 0) {
                $spreadDetail = null;
            } elseif ($changingCount === 1) {
                $spreadDetail = __('forecast_spread_detail_one', ['amount' => $forecastGap]);
            } else {
                $spreadDetail = __('forecast_spread_detail_total', ['count' => $changingCount, 'amount' => $forecastGap]);
            }

        @endphp
        <div id="schedule-forecast" data-forecast-state="behind" x-data="{ open: false, showSpreadDialog: false, spreadUrl: @js(localizedRoute('localized.piggy-banks.spread-shortfall', ['piggy_id' => $piggyBank->id])), spreadAmounts: @js($forecast['spreadDetail']) }" class="-mx-4 -mt-4 mb-4 rounded-t-lg border-b border-orange-200 bg-orange-50">
            <button type="button"
                    @click="open = !open"
                    :aria-expanded="open.toString()"
                    aria-controls="schedule-forecast-options"
                    class="flex min-h-11 w-full cursor-pointer items-start gap-2 px-4 py-2.5 text-left text-sm text-orange-800">
                <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-orange-600" aria-hidden="true"></span>
                <span class="flex flex-1 flex-col gap-1">
                    <span>{!! __('forecast_behind', ['total' => '<strong>'.e($forecastEndTotal).'</strong>', 'amount' => '<strong>'.e($forecastGap).'</strong>']) !!}</span>
                    <span class="inline-flex items-center gap-1 font-semibold">
                        <span class="underline" x-text="open ? @js(__('forecast_hide')) : @js(__('forecast_see_options'))">{{ __('forecast_see_options') }}</span>
                        <svg class="h-4 w-4 transition-transform" :class="{ 'rotate-180': open }" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M19 9l-7 7-7-7" /></svg>
                    </span>
                </span>
            </button>
            <div id="schedule-forecast-options" x-show="open" x-cloak class="flex flex-col gap-2 px-3 pb-3">
                <button type="button"
                        class="schedule-forecast-add-button flex min-h-14 w-full cursor-pointer items-center gap-3 rounded-lg border border-orange-200 bg-white p-3 text-left"
                        data-amount="{{ \App\Helpers\CurrencyHelper::hasDecimalPlaces($piggyBank->currency) ? $forecast['gap'] : (string) (int) $forecast['gap'] }}"
                        data-hint="{{ __('forecast_add_now_hint', ['amount' => $forecastGap]) }}">
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-green-100" aria-hidden="true">
                        <svg class="h-4 w-4 text-green-800" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 16 16"><path d="M8 3v10M3 8h10" /></svg>
                    </span>
                    <span class="flex flex-col">
                        <span class="text-sm font-semibold text-gray-900">{{ __('forecast_add_now') }}</span>
                        <span class="text-sm text-gray-600">{{ __('forecast_add_now_detail', ['amount' => $forecastGap]) }}</span>
                    </span>
                </button>
                @if($spreadCount > 0)
                    <button type="button"
                            @click="showSpreadDialog = true"
                            class="schedule-forecast-spread-button flex min-h-14 w-full cursor-pointer items-center gap-3 rounded-lg border border-orange-200 bg-white p-3 text-left">
                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-blue-100" aria-hidden="true">
                            <svg class="h-4 w-4 text-blue-800" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 16 16"><path d="M2 13h3v-3h3V7h3V4h3" /></svg>
                        </span>
                        <span class="flex flex-col">
                            <span class="text-sm font-semibold text-gray-900">{{ __('forecast_spread') }}</span>
                            <span class="text-sm text-gray-600">{{ $spreadDetail }}</span>
                        </span>
                    </button>
                @endif
            </div>

            @if($spreadCount > 0)
                <template x-if="showSpreadDialog">
                    <x-confirmation-dialog show="showSpreadDialog">
                        {{-- The same sentence and "new amounts" box as the Skip dialog (#1048), from
                             ScheduledSavingSkipService::spreadDetail(), so the page does no money arithmetic --}}
                        <x-slot:title>
                            <span class="block font-semibold text-gray-900">{{ __('forecast_spread_dialog_title') }}</span>
                            <span id="schedule-forecast-spread-amount" class="block whitespace-nowrap text-gray-600">{{ $forecastGap }}</span>
                        </x-slot>

                        <x-slot:content>
                            <div id="schedule-forecast-spread-rows" class="text-left">
                                <x-spread-amounts detail="spreadAmounts" box-class="border-gray-200 bg-gray-50" />
                                <p class="mt-2 text-sm text-gray-600">{{ __('skip_dialog_unchanged') }}</p>
                            </div>
                        </x-slot:content>

                        <x-slot:actions>
                            <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                                <x-danger-button
                                    @click="showSpreadDialog = false; performSpreadShortfall(spreadUrl, {{ $piggyBank->id }})"
                                    class="w-[200px] sm:w-auto justify-center sm:justify-start"
                                >
                                    {{ __('Yes, proceed') }}
                                </x-danger-button>

                                <x-secondary-button
                                    @click="showSpreadDialog = false"
                                    class="w-[200px] sm:w-auto justify-center sm:justify-start"
                                >
                                    {{ __('No, cancel') }}
                                </x-secondary-button>
                            </div>
                        </x-slot:actions>
                    </x-confirmation-dialog>
                </template>
            @endif
        </div>
    @endif
@endif

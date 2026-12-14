<?php
$placeholders = [
'tr' => 'gg.aa.yyyy',
'en' => 'mm/dd/yyyy',
'fr' => 'jj/mm/aaaa',
];

// Get the current language
$language = app()->getLocale(); // Gets the current locale, e.g., 'tr', 'en', etc.
$currentPlaceholder = $placeholders[$language];
?>

<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-900 leading-tight">
            {{ __('Create Piggy Bank') }}
        </h2>
    </x-slot>

    <div class="py-4 px-4">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-xs rounded-lg">
                <div class="py-4 px-6">
                    <h1 class="text-lg font-semibold mb-4">{{ __('Step 3 of 3') }}</h1>

                    @if(session(\App\Http\Controllers\PiggyBankCreateController::PLAN_NOTICE_SESSION_KEY))
                        <div class="mb-4 bg-blue-50 border-l-4 border-blue-400 p-3 rounded-sm">
                            <p class="text-sm text-blue-800">{{ session(\App\Http\Controllers\PiggyBankCreateController::PLAN_NOTICE_SESSION_KEY) }}</p>
                        </div>
                    @endif


                    <div class="mb-6">
                        <label id="saving_date_label" for="saving_date" class="block text-gray-700 font-medium mb-2">
                            {{ __('pick_date_target_date_label') }}
                        </label>
                        <div class="relative">
                            <input type="date" id="saving_date" name="saving_date"
                                   class="block w-full border-gray-300 rounded-lg shadow-xs focus:border-blue-500 focus:ring-blue-500 pointer-coarse:pr-10 pointer-coarse:[&::-webkit-calendar-picker-indicator]:opacity-0"
                                   min="{{ app(\App\Services\SavingDayService::class)->firstSavingFloor(session('pick_date_step1.start_date'))->format('Y-m-d') }}"
                                   @guest data-browser-min data-first-saving-date="{{ session('pick_date_step1.start_date') }}" @endguest
                                    value="{{ session('pick_date_step3.date', '') }}" />
                            <x-date-input-icon />
                        </div>
                        <p id="dateError" class="text-red-500 text-sm mt-1 hidden">
                            {{ __('Please pick a valid future date.') }}
                        </p>

                        <div class="hidden text-gray-400"></div>

                    </div>

                    <div class="mb-8 bg-gray-50 p-6 rounded-lg border border-gray-200">

                        <div class="space-y-4">


                            <!-- Price Display -->
                            <div class="flex justify-between items-baseline">
                                <span class="text-gray-700 break-normal">{{ __('Saving Goal Amount') }}:</span>
                                <div class="flex items-baseline gap-2 text-right flex-wrap justify-end min-w-[120px]">
                                    {{ session('pick_date_step1.price')->formatToLocale(App::getLocale()) }}
                                </div>
                            </div>

                            <!-- Starting Amount Display (only shown if exists) -->
                            @if(session('pick_date_step1.starting_amount'))
                                <div class="flex justify-between items-baseline">
                                    <span class="text-gray-700 break-normal">{{ __('Initial Deposit') }}:</span>
                                    <div class="flex items-baseline gap-2 text-right flex-wrap justify-end min-w-[120px]">
                                        {{ session('pick_date_step1.starting_amount')->formatToLocale(App::getLocale()) }}
                                    </div>
                                </div>
                            @endif


                            <!-- Target Amount Display -->
                            @php
                                $startingAmount = session('pick_date_step1.starting_amount');
                                // Only proceed with calculation if starting amount exists and is not zero
                                if ($startingAmount && !$startingAmount->isZero()) {
                                    $price = session('pick_date_step1.price');
                                    $targetAmount = $price->minus($startingAmount);
                            @endphp
                            <div class="flex justify-between items-baseline">
                                <span class="text-gray-700 break-normal">{{ __('Target Amount') }}:</span>
                                <div class="flex items-baseline gap-2 text-right flex-wrap justify-end min-w-[120px]">
                                    {{ $targetAmount->formatToLocale(App::getLocale()) }}
                                </div>
                            </div>
                            @php
                                }
                            @endphp


                        </div>


                    </div>


                    {{-- Frequency Options Container --}}
                    <div id="frequencyOptions" class="mt-8 hidden">
                        <h2 id="frequencyTitle" class="text-lg font-semibold mb-6">{{ __('Select your saving frequency') }}</h2>
                        @include('create-piggy-bank.common.saving-load-line')
                        <div class="space-y-6">
                            <!-- Will be populated by JavaScript -->
                        </div>
                    </div>

                    <script>
                        window.Laravel = {
                            locale: "{{ app()->getLocale() }}",
                            translations: @json(trans()->getLoader()->load(app()->getLocale(), '*', '*')),
                            routes: {
                                calculateFrequencies: '{{ route("create-piggy-bank.pick-date.calculate-frequencies", ["locale" => app()->getLocale()]) }}',
                                storeFrequency: '{{ route("create-piggy-bank.pick-date.store-frequency", ["locale" => app()->getLocale()]) }}'
                            },
                            defaultImage: '{{ asset("images/default_piggy_bank.png") }}',
                            // The saving day chosen inside the cards, restored on Previous and from a draft (#233)
                            savingDay: @json(['weekday' => session('pick_date_step3.weekday'), 'day_of_month' => session('pick_date_step3.day_of_month')]),
                            savingDayHint: @json(app(\App\Services\SavingDayService::class)->pickerHint(session('pick_date_step1.start_date'))),
                            weekdayNames: @json(app(\App\Services\SavingDayService::class)->weekdayNames())
                        }
                    </script>
                    @vite(['resources/js/pick-date-strategy-frequency-options.js'])

                    <!-- Action Buttons -->
                    <div class="flex flex-col items-center sm:items-start space-y-4 sm:flex-row sm:justify-between sm:space-y-0 mt-6">

                        <div x-data="{ showConfirmCancel: false }">
                            <!-- Cancel button -->
                            <x-danger-button @click="showConfirmCancel = true" class="w-[200px] sm:w-auto justify-center sm:justify-start">
                                {{ __('Cancel') }}
                            </x-danger-button>

                            <!-- Confirmation dialog component -->
                            <x-confirmation-dialog>
                                <x-slot:title>
                                    {{ __('Are you sure you want to cancel?') }}
                                </x-slot>

                                <x-slot:actions>
                                    <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                                        <form action="{{ localizedRoute('localized.create-piggy-bank.cancel') }}" method="POST" class="block">
                                            @csrf
                                            <x-danger-button type="submit" class="w-[200px] sm:w-auto justify-center sm:justify-start">
                                                {{ __('Yes, cancel') }}
                                            </x-danger-button>
                                        </form>

                                        <x-secondary-button
                                            @click="showConfirmCancel = false"
                                            class="w-[200px] sm:w-auto justify-center sm:justify-start"
                                        >
                                            {{ __('No, continue') }}
                                        </x-secondary-button>
                                    </div>
                                </x-slot:actions>
                            </x-confirmation-dialog>
                        </div>

                        <form method="GET" action="{{ localizedRoute('localized.create-piggy-bank.step-2.get') }}" class="inline">
                            <x-secondary-button type="submit" class="w-[200px] sm:w-auto justify-center sm:justify-start">
                                {{ __('Previous') }}
                            </x-secondary-button>
                        </form>

                        <form method="POST" action="{{ localizedRoute('localized.create-piggy-bank.pick-date.show-summary') }}">
                            @csrf
                            <x-primary-button type="submit" id="nextButton" disabled class="w-[200px] sm:w-auto justify-center sm:justify-start disabled:bg-gray-400 disabled:cursor-not-allowed  disabled:hover:bg-gray-300">
                                {{ __('Next') }}
                            </x-primary-button>
                        </form>
                    </div>

                    {{-- Filled by the frequency JS when an option card renders without a matching
                         income row (#76). Below the buttons on purpose: a hint for the few, not a
                         precondition for the screen. --}}
                    <div id="incomeShareMissing" class="mt-6 bg-blue-50 border-l-4 border-blue-400 p-4 hidden">
                        <p class="text-sm text-blue-700"></p>
                    </div>

                </div>
            </div>
        </div>
    </div>
</x-app-layout>


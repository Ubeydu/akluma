@section('title', __('Create Piggy Bank') . ' - ' . __('app_name'))
@section('og_title', __('Create Piggy Bank') . ' - ' . __('app_name'))

<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-900 leading-tight">
            {{ __('Create Piggy Bank') }}
        </h2>
    </x-slot>

    <div class="py-4 px-4">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-xs rounded-lg">
                <div class="py-4 px-6">
                    <h1 class="text-lg font-semibold mb-4">{{ __('Step 1 of 3') }}</h1>

                    @guest
                        <div class="mb-6 w-full rounded-md bg-blue-50 p-4 text-sm text-blue-800 shadow-md border border-blue-200">
                            {{ __('guest.step1.draft_info_banner') }}
                        </div>
                    @endguest

                    @php
                        // One currency for the picker, the note and the cents boxes: the stored plan's, else the account's, else the session's (#908)
                        // A failed submit comes back on the picked currency, since a pick no longer switches the account's (#236)
                        $step1Currency = old('currency') ?? session('pick_date_step1.currency') ?? (auth()->check() ? auth()->user()->currency : session('currency'));
                        $step1Currency = \App\Helpers\CurrencyHelper::exists($step1Currency) ? $step1Currency : config('app.default_currency');
                        $step1HasCents = \App\Helpers\CurrencyHelper::hasDecimalPlaces($step1Currency);

                        // step2() casts both cents to integers before validating, so the old values come back as "5" or "0" (#236)
                        $step1PriceCents = old('price_cents') !== null
                            ? str_pad((string) old('price_cents'), 2, '0', STR_PAD_LEFT)
                            : (session('pick_date_step1.price') ? (explode('.', session('pick_date_step1.price')->getAmount())[1] ?? '00') : '00');
                        $step1StartingCents = old('starting_amount_cents') !== null
                            ? (filled(old('starting_amount_whole')) ? str_pad((string) old('starting_amount_cents'), 2, '0', STR_PAD_LEFT) : '')
                            : (session('pick_date_step1.starting_amount') ? (explode('.', session('pick_date_step1.starting_amount')->getAmount())[1] ?? '00') : '');
                    @endphp

                    <form  id="mainForm" method="POST" action="{{ localizedRoute('localized.create-piggy-bank.step-2') }}">
                        @csrf

                        <!-- Name -->
                        <div class="mb-8">
                            <x-input-label for="name" class="font-semibold text-gray-900">
                                {!! __('1. I am saving for (required field)') !!}
                            </x-input-label>
                            <x-text-input id="name" name="name" type="text" class="mt-2 block w-full" required maxlength="255" autocomplete="on" :value="old('name', session('pick_date_step1.name'))" placeholder="{{ __('step1_name_placeholder') }}"/>
                            <p id="name-count" class="text-gray-400 text-xs mt-1">0 / 255</p>
                            <x-input-error :messages="$errors->get('name')" class="mt-2" />
                        </div>

                        <!-- Price -->
                        <div class="mb-8">
                            <x-input-label for="price_whole" class="font-semibold text-gray-900"> {!! __('2. The amount I want to save (required field)') !!} </x-input-label>
                            <div class="flex gap-2 items-start mt-2">
                                <!-- Whole number part -->
                                <div class="flex-1 min-w-0">
                                    <x-text-input
                                        id="price_whole"
                                        name="price_whole"
                                        type="text"
                                        inputmode="numeric"
                                        pattern="[1-9][0-9]{2,9}"
                                        min="100"
                                        :value="old('price_whole', session('pick_date_step1.price') ? explode('.', session('pick_date_step1.price')->getAmount())[0] : '')"
                                        onkeypress="return (function(evt) {
                                            const value = this.value;

                                            // Check for non-numeric input
                                            if (!/[0-9]/.test(evt.key)) {
                                                const errorDiv = document.getElementById('price_whole_error_numbers');
                                                errorDiv.classList.remove('hidden');
                                                setTimeout(() => {
                                                    errorDiv.classList.add('hidden');
                                                }, 3000);
                                                return false;
                                            }

                                            // Check for initial zero
                                            if (value === '' && evt.key === '0') {
                                                const errorDiv = document.getElementById('price_whole_error_numbers');
                                                errorDiv.classList.remove('hidden');
                                                setTimeout(() => {
                                                    errorDiv.classList.add('hidden');
                                                }, 3000);
                                                return false;
                                            }

                                            // Check length
                                            if (value.length >= 10) {
                                                const errorDiv = document.getElementById('price_whole_error_length');
                                                errorDiv.classList.remove('hidden');
                                                setTimeout(() => {
                                                    errorDiv.classList.add('hidden');
                                                }, 3000);
                                                return false;
                                            }

                                            return true;
                                        }).call(this, window.event || arguments[0])"
                                        class="block w-full"
                                        required
                                        oninput="updateFormattedPrice(this.value, 'formatted_price');"
                                        onpaste="return (function(evt) {
                                            const pastedData = (evt.clipboardData || window.clipboardData).getData('text');

                                            // Check for non-numeric input
                                            if (!/^[0-9]+$/.test(pastedData)) {
                                                const errorDiv = document.getElementById('price_whole_error_numbers');
                                                errorDiv.classList.remove('hidden');
                                                setTimeout(() => {
                                                    errorDiv.classList.add('hidden');
                                                }, 3000);
                                                return false;
                                            }

                                            // Check length
                                            if (pastedData.length > 10) {
                                                const errorDiv = document.getElementById('price_whole_error_length');
                                                errorDiv.classList.remove('hidden');
                                                setTimeout(() => {
                                                    errorDiv.classList.add('hidden');
                                                }, 3000);
                                                return false;
                                            }

                                            return true;
                                        }).call(this, window.event || arguments[0])"
                                    />

                                    <div id="price_whole_error_numbers" class="text-red-500 text-sm mt-1 hidden">
                                        {{ __('price_whole_numbers_only') }}
                                    </div>
                                    <div id="price_whole_error_length" class="text-red-500 text-sm mt-1 hidden">
                                        {{ __('price_whole_length_exceeded') }}
                                    </div>

                                </div>


                                <!-- The cents parts are always rendered and hidden for a zero-decimal currency, so a currency switch can show them in the browser (#236) -->
                                <div data-cents-part class="flex items-center mt-2 {{ $step1HasCents ? '' : 'hidden' }}">
                                    <span class="text-lg">.</span>
                                </div>

                                <!-- Decimal/cents part -->
                                <div data-cents-part class="w-12 {{ $step1HasCents ? '' : 'hidden' }}">
                                    <x-text-input
                                        :disabled="! $step1HasCents"
                                        id="price_cents"
                                        name="price_cents"
                                        type="text"
                                        inputmode="numeric"
                                        pattern="\d{1,2}"
                                        onfocus="this.dataset.cleared = 'false';"
                                        oninput="this.value = this.value.replace(/\D/g, '').slice(0, 2);"
                                        onblur="if (this.value === '') this.value = '00';"
                                        :value="$step1PriceCents"
                                        class="block w-full"
                                        required
                                    />
                                </div>

                                <!-- Currency -->
                                <div class="w-32 shrink-0">
                                    <x-currency-picker id="currency" align="right" class="w-full" :selected="$step1Currency" />
                                </div>


                            </div>

                            <div class="flex items-center gap-4 mt-1">
                                <p id="formatted_price" class="text-gray-500 text-sm italic"></p>
                                <p class="text-gray-400 text-xs mt-1">{{ __('minimum amount 100') }},</p>
                            </div>

                            <x-currency-decimals-note :currency="$step1Currency" />

                            <!-- Error messages -->
                            <div class="mt-2">
                                <x-input-error :messages="$errors->get('price_whole')" />
                                <x-input-error :messages="$errors->get('price_cents')" />
                            </div>
                        </div>

                        <!-- First saving date (#887): Tomorrow, Today or another date (#962) -->
                        @php
                            $startDateToday = app(\App\Services\SavingDayService::class)->todayDate()->format('Y-m-d');
                            $storedStartDate = old('start_date', session('pick_date_step1.start_date'));
                            // A fresh step 1 opens on Today, where most savers start (owner, 2026-11-06)
                            $startChoice = old('start_choice') ?? match (true) {
                                ! session()->has('pick_date_step1') => \App\Enums\FirstSavingChoice::Today->value,
                                empty($storedStartDate) => \App\Enums\FirstSavingChoice::Tomorrow->value,
                                // A date that has passed now means today, as the summary says (#962)
                                $storedStartDate <= $startDateToday => \App\Enums\FirstSavingChoice::Today->value,
                                default => \App\Enums\FirstSavingChoice::Other->value,
                            };
                        @endphp
                        <fieldset class="mb-6" x-data="{ startChoice: @js($startChoice) }">
                            <legend class="block text-sm font-semibold text-gray-900">{{ __('3. First saving date') }}</legend>
                            <div class="mt-2 flex flex-wrap gap-x-6 gap-y-3">
                                @foreach([
                                    \App\Enums\FirstSavingChoice::Today->value => __('first_saving_choice_today'),
                                    \App\Enums\FirstSavingChoice::Tomorrow->value => __('first_saving_choice_tomorrow'),
                                    \App\Enums\FirstSavingChoice::Other->value => __('first_saving_choice_other'),
                                ] as $choiceValue => $choiceLabel)
                                    <label class="flex items-center gap-2 cursor-pointer">
                                        <input type="radio" name="start_choice" value="{{ $choiceValue }}" x-model="startChoice"
                                               class="h-5 w-5 text-blue-600 border-gray-300 focus:ring-blue-500"
                                               @checked($startChoice === $choiceValue) />
                                        <span class="text-gray-900">{{ $choiceLabel }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <p x-show="startChoice === @js(\App\Enums\FirstSavingChoice::Today->value)" @if($startChoice !== \App\Enums\FirstSavingChoice::Today->value) style="display: none" @endif class="mt-2 text-sm text-gray-600">
                                {{ __('first_saving_today_no_reminder') }}
                            </p>
                            <div x-show="startChoice === @js(\App\Enums\FirstSavingChoice::Other->value)" @if($startChoice !== \App\Enums\FirstSavingChoice::Other->value) style="display: none" @endif class="relative mt-3 w-full sm:w-64">
                                <label for="start_date" class="sr-only">{{ __('first_saving_choice_other') }}</label>
                                <input type="date" id="start_date" name="start_date"
                                       class="block w-full border-gray-300 rounded-md shadow-xs focus:border-indigo-500 focus:ring-indigo-500 pointer-coarse:pr-10 pointer-coarse:[&::-webkit-calendar-picker-indicator]:opacity-0"
                                       min="{{ $startDateToday }}"
                                       @guest data-browser-min @endguest
                                       :required="startChoice === @js(\App\Enums\FirstSavingChoice::Other->value)"
                                       value="{{ $startChoice === \App\Enums\FirstSavingChoice::Other->value ? $storedStartDate : '' }}" />
                                <x-date-input-icon />
                            </div>
                            <input type="hidden" id="start_date_timezone" name="timezone" value="" />
                            <x-input-error :messages="$errors->get('start_date')" class="mt-2" />
                        </fieldset>

                        <div class="flex justify-center mb-6 mt-4">
                            <button type="button" id="detailsToggle" class="w-[200px] sm:w-auto inline-flex items-center justify-center px-4 py-2 text-sm font-medium rounded-md bg-gray-50 text-indigo-600 hover:bg-indigo-50 hover:text-indigo-700 border border-gray-200 shadow-xs transition-colors duration-200 cursor-pointer">
                                <span id="toggleText">{{ __('Show Details') }}</span>
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 ml-2 transition-transform" id="toggleIcon" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                </svg>
                            </button>
                        </div>


                        <div id="detailsContainer" class="hidden">
                        <!-- Link (Optional) -->
                        <div class="mb-8">
                            <x-input-label for="link" :value="__('4. Link (optional field)')" class="font-semibold text-gray-900" />
                            <div class="flex flex-col md:flex-row gap-4 mt-2">
                                <div class="grow">
                                    <x-text-input
                                        id="link"
                                        name="link"
                                        type="url"
                                        class="mt-1 block w-full"
                                        maxlength="1000"
                                        :value="old('link', session('pick_date_step1.link'))"
                                        placeholder="{{ __('step1_link_placeholder') }}"
                                    />
                                    <p id="link-count" class="text-gray-400 text-xs mt-1">0 / 1000</p>
                                    <x-input-error :messages="$errors->get('link')" class="mt-2" />
                                </div>

                                <div class="w-full md:w-48 mt-1">
                                    @php
                                        $preview = session('pick_date_step1.preview');
                                        $imageUrl = $preview['image'] ?? asset('images/default_piggy_bank.png');
                                    @endphp
                                    <div class="aspect-square h-32 md:aspect-auto md:h-48 relative overflow-hidden rounded-lg shadow-xs bg-gray-50">
                                        <!-- Loading spinner overlay -->
                                        <div
                                            id="preview-loading"
                                            class="absolute inset-0 bg-white/80 flex items-center justify-center opacity-0 invisible transition-all duration-300 z-20"
                                        >
                                            <div class="animate-spin rounded-full h-8 w-8 border-4 border-indigo-500 border-t-transparent"></div>
                                        </div>

                                        <!-- Error message overlay -->
                                        <div
                                            id="preview-error"
                                            class="absolute inset-0 bg-white/80 flex items-center justify-center opacity-0 invisible transition-all duration-300 z-20"
                                        >
                                            <span class="text-red-500 text-sm px-4 text-center">
                                                {{ __('Could not load image preview') }}
                                            </span>
                                        </div>

                                        <!-- Image container -->
                                        <div class="relative w-full h-full">
                                            <img
                                                id="preview-image-current"
                                                src="{{ $imageUrl }}"
                                                alt="Current preview"
                                                class="absolute inset-0 w-full h-full object-contain transition-opacity duration-500"
                                            />
                                            <img
                                                id="preview-image-next"
                                                src="{{ $imageUrl }}"
                                                alt="Next preview"
                                                class="absolute inset-0 w-full h-full object-contain opacity-0 transition-opacity duration-500"
                                            />
                                        </div>
                                    </div>
                                </div>


                            </div>
                        </div>

                        <!-- Details (Optional) -->
                        <div class="mb-8">
                            <x-input-label for="details" :value="__('5. Details (optional field)')" class="font-semibold text-gray-900" />
                            <textarea id="details" name="details" rows="4" maxlength="5000" class="mt-2 block w-full rounded-md shadow-xs border-gray-300 focus:ring-3 focus:ring-opacity-50" placeholder="{{ __('step1_details_placeholder') }}">{{ old('details', session('pick_date_step1.details')) }}</textarea>
                            <p id="details-count" class="text-gray-400 text-xs mt-1">0 / 5000</p>
                            <x-input-error :messages="$errors->get('details')" class="mt-2" />
                        </div>


                        <!-- Starting Amount (Optional) -->
                        <div class="mb-8">
                            <x-input-label for="starting_amount_whole" class="flex items-center gap-1 font-semibold text-gray-900">
                                {{ __('6. I already saved some money (optional field)') }}
                                <x-info-tooltip class="block sm:hidden"
                                                bubble-class="w-64 px-4 right-0 left-auto sm:left-1/2 sm:-translate-x-1/2"
                                                bubble-style="max-width: calc(100vw - 1rem);"
                                                :text="__('I already saved some money Tooltip Info')" />
                            </x-input-label>

                            <div class="flex gap-2 items-start mt-2">
                                <!-- Whole number part -->
                                <div class="flex-1 min-w-0">
                                    <style>
                                        @media (max-width: 640px) {
                                            #starting_amount_whole::placeholder {
                                                color: transparent !important;
                                                opacity: 0 !important;
                                            }
                                        }
                                    </style>

                                    <x-text-input
                                        id="starting_amount_whole"
                                        name="starting_amount_whole"
                                        type="text"
                                        inputmode="numeric"
                                        pattern="[0-9]{1,9}"
                                        placeholder="{{ __('step1_starting_amount_whole_placeholder') }}"
                                        :value="old('starting_amount_whole', session('pick_date_step1.starting_amount') ? explode('.', session('pick_date_step1.starting_amount')->getAmount())[0] : '')"
                                        onkeypress="return (function(evt) {
                                            const value = this.value;

                                            // Check for non-numeric input
                                            if (!/[0-9]/.test(evt.key)) {
                                                const errorDiv = document.getElementById('starting_amount_error_numbers');
                                                errorDiv.classList.remove('hidden');
                                                setTimeout(() => {
                                                    errorDiv.classList.add('hidden');
                                                }, 3000);
                                                return false;
                                            }

                                            // Check for initial zero
                                            if (value === '' && evt.key === '0') {
                                                const errorDiv = document.getElementById('starting_amount_error_numbers');
                                                errorDiv.classList.remove('hidden');
                                                setTimeout(() => {
                                                    errorDiv.classList.add('hidden');
                                                }, 3000);
                                                return false;
                                            }

                                            // Check length
                                            if (value.length >= 10) {
                                                const errorDiv = document.getElementById('starting_amount_error_length');
                                                errorDiv.classList.remove('hidden');
                                                setTimeout(() => {
                                                    errorDiv.classList.add('hidden');
                                                }, 3000);
                                                return false;
                                            }

                                            return true;
                                        }).call(this, window.event || arguments[0])"
                                        onpaste="return (function(evt) {
                                            const pastedData = (evt.clipboardData || window.clipboardData).getData('text');

                                            // Check for non-numeric input
                                            if (!/^[0-9]+$/.test(pastedData)) {
                                                const errorDiv = document.getElementById('starting_amount_error_numbers');
                                                errorDiv.classList.remove('hidden');
                                                setTimeout(() => {
                                                    errorDiv.classList.add('hidden');
                                                }, 3000);
                                                return false;
                                            }

                                            // Check length
                                            if (pastedData.length > 10) {
                                                const errorDiv = document.getElementById('starting_amount_error_length');
                                                errorDiv.classList.remove('hidden');
                                                setTimeout(() => {
                                                    errorDiv.classList.add('hidden');
                                                }, 3000);
                                                return false;
                                            }

                                            return true;
                                        }).call(this, window.event || arguments[0])"
                                        oninput="
                                            const centsInput = document.getElementById('starting_amount_cents');
                                            if (centsInput) centsInput.value = (this.value === '' || this.value === '0') ? '' : '00';
                                            updateFormattedPrice(this.value, 'formatted_starting_amount_whole');
                                        "
                                        class="block w-full"
                                    />

                                    <div id="starting_amount_error_numbers" class="text-red-500 text-sm mt-1 hidden">
                                        {{ __('starting_amount_numbers_only') }}
                                    </div>
                                    <div id="starting_amount_error_length" class="text-red-500 text-sm mt-1 hidden">
                                        {{ __('starting_amount_length_exceeded') }}
                                    </div>


                                </div>

                                <div data-cents-part class="flex items-center mt-2 {{ $step1HasCents ? '' : 'hidden' }}">
                                    <span class="text-lg">.</span>
                                </div>

                                <!-- Decimal/cents part -->
                                <div data-cents-part class="w-12 {{ $step1HasCents ? '' : 'hidden' }}">
                                    <x-text-input
                                        :disabled="! $step1HasCents"
                                        id="starting_amount_cents"
                                        name="starting_amount_cents"
                                        type="text"
                                        inputmode="numeric"
                                        pattern="\d{1,2}"
                                        :value="$step1StartingCents"
                                        oninput="this.value = this.value.replace(/\D/g, '').slice(0, 2);"
                                        class="block w-full"
                                    />
                                </div>

                                <!-- Currency -->
                                <div class="w-24">
                                    <x-text-input
                                        data-currency-code
                                        id="starting_amount_currency"
                                        type="text"
                                        class="block w-full text-center"
                                        readonly
                                        value="{{ $step1Currency }}"
                                    />
                                </div>


                            </div>

                            <div class="flex items-center gap-4 mt-1">
{{--                                <p class="text-gray-500 text-sm">{{ __('maximum amount 9,999,999,999') }}</p>--}}
                                <p id="formatted_starting_amount_whole" class="text-gray-500 text-sm italic"></p>
                            </div>



                            <!-- Error messages -->
                            <div class="mt-2">
                                <x-input-error :messages="$errors->get('starting_amount_whole')" />
                                <x-input-error :messages="$errors->get('starting_amount_cents')" />
                                <p id="amount-warning" class="text-red-500 text-sm mt-2 hidden">
                                    {{ __('Starting amount cannot be greater than or equal to your saving goal. Please put a smaller amount.') }}
                                </p>
                                <p id="difference-amount-warning" class="text-red-500 text-sm mt-2 hidden">
                                    {{ __('The difference between starting amount and your saving goal cannot be less than 100. Please check.') }}
                                </p>
                            </div>
                        </div>
                        </div>


                    </form>



                    @auth
                        <p class="text-sm text-gray-500 mt-6">
                            {{ __('scheduled_switch_to_classic_hint') }}
                            <a href="{{ localizedRoute('localized.create-piggy-bank.clear-preference') }}"
                               class="text-indigo-600 hover:text-indigo-800 underline">
                                {{ __('scheduled_switch_to_classic_link') }}
                            </a>
                        </p>
                    @endauth

                    <!-- Action Buttons -->
                    <div class="flex flex-col items-center sm:items-start space-y-4 sm:flex-row sm:justify-between sm:space-y-0 mt-6">
                        <div x-data="{ showConfirmCancel: false }">
                            <!-- Cancel button -->
                            <x-danger-button @click="showConfirmCancel = true" class="w-[200px] sm:w-auto justify-center sm:justify-start cursor-pointer">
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
                                            <x-danger-button type="submit" class="w-[200px] sm:w-auto justify-center sm:justify-start cursor-pointer">
                                                {{ __('Yes, cancel') }}
                                            </x-danger-button>
                                        </form>

                                        <x-secondary-button
                                            @click="showConfirmCancel = false"
                                            class="w-[200px] sm:w-auto justify-center sm:justify-start cursor-pointer"
                                        >
                                            {{ __('No, continue') }}
                                        </x-secondary-button>
                                    </div>
                                </x-slot:actions>
                            </x-confirmation-dialog>
                        </div>

                        <form action="{{ localizedRoute('localized.create-piggy-bank.clear') }}" method="POST">
                            @csrf
                            <x-secondary-button type="submit" class="w-[200px] sm:w-auto justify-center sm:justify-start cursor-pointer">
                                {{ __('Clear') }}
                            </x-secondary-button>
                        </form>

                        <x-primary-button form="mainForm" type="submit" id="nextButton" disabled class="w-[200px] sm:w-auto justify-center sm:justify-start disabled:bg-gray-400 disabled:cursor-not-allowed  disabled:hover:bg-gray-300 cursor-pointer">
                            {{ __('Next') }}
                        </x-primary-button>
                    </div>

                    </div>
                </div>
            </div>

    </div>

    <script>
        window.Laravel = {
            locale: "{{ app()->getLocale() }}"
        };

        const translations = {
            formattedPrice: @json(__('formatted: :value')),
            showDetails: @json(__('Show Details')),
            hideDetails: @json(__('Hide Details'))
        };

        const linkPreviewUrl = '{{ route('create-piggy-bank.api.link-preview') }}';

    </script>

    @vite(['resources/js/create-piggy.js'])
</x-app-layout>

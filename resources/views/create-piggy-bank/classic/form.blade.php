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
                    <h1 class="text-lg font-semibold mb-2">{{ __('Classic Piggy Bank') }}</h1>
                    <p class="text-gray-600 mb-8">{{ __('classic_form_subtitle') }}</p>

                    @guest
                        <div class="mb-6 w-full rounded-md bg-blue-50 p-4 text-sm text-blue-800 shadow-md border border-blue-200">
                            {{ __('classic_form_guest_banner') }}
                        </div>
                    @endguest

                    @php
                        // The currency the picker starts on, so the amount fields start with its rules
                        $initialCurrency = old('currency', auth()->check() ? auth()->user()->currency : session('currency'));
                        $initialCurrency = \App\Helpers\CurrencyHelper::exists($initialCurrency) ? $initialCurrency : config('app.default_currency');
                    @endphp

                    <form id="classicForm" method="POST"
                          action="{{ auth()->check() ? localizedRoute('localized.create-piggy-bank.classic.store') : '#' }}">
                        @csrf

                        {{-- Name (required) --}}
                        <div class="mb-8 mt-6">
                            <x-input-label for="name" class="font-semibold text-gray-900">
                                {{ __('1. Name your piggy bank (required field)') }}
                            </x-input-label>
                            <x-text-input
                                id="name"
                                name="name"
                                type="text"
                                class="mt-2 block w-full"
                                required
                                maxlength="255"
                                autocomplete="on"
                                :value="old('name')"
                                placeholder="{{ __('classic_form_name_placeholder') }}"
                            />
                            <p id="name-count" class="text-gray-400 text-xs mt-1">0 / 255</p>
                            <x-input-error :messages="$errors->get('name')" class="mt-2" />
                        </div>

                        {{-- Currency (required) --}}
                        <div class="mb-8">
                            <x-input-label for="currency" class="font-semibold text-gray-900">
                                {{ __('2. Currency (required field)') }}
                            </x-input-label>
                            <x-currency-picker id="currency" class="mt-2 w-full sm:w-80" :selected="$initialCurrency" />
                            <x-currency-decimals-note :currency="$initialCurrency" />
                            <x-input-error :messages="$errors->get('currency')" class="mt-2" />
                        </div>

                        {{--
                            Target and date (both optional, #594 and #1104), each explained by a
                            tooltip beside its label instead of a sentence under it, in one block straight
                            after the currency because both amount fields follow it: the script
                            below keeps their decimals and the currency code beside them in step
                            with the select (#680). The date gets its earliest day from the server
                            for a signed-in saver only. A guest has no saved timezone, so the
                            server check alone decides, with the browser timezone the hidden
                            input posts.
                        --}}
                        <div class="mb-8 space-y-3.5">
                            <div>
                                <p class="font-semibold text-sm text-gray-900">{{ __('classic_target_date_block_label') }}</p>
                                <p class="text-gray-500 text-xs mt-1">{{ __('classic_target_date_block_hint') }}</p>
                            </div>

                            <div>
                                <div class="flex items-center">
                                    <x-input-label for="classic_target" class="text-gray-700" :value="__('classic_target_edit_label')" />
                                    <x-info-tooltip class="inline-block ml-1" icon-class="text-gray-600 hover:text-gray-800"
                                                    bubble-class="w-48 px-3" edge-aware :text="__('classic_target_tooltip')" />
                                </div>
                                <div class="mt-1.5 flex items-center gap-2">
                                    <x-amount-input id="classic_target" name="classic_target" class="block w-full sm:w-48"
                                                    :has-decimals="\App\Helpers\CurrencyHelper::hasDecimalPlaces($initialCurrency)"
                                                    value="{{ old('classic_target') }}" />
                                    <span class="text-sm text-gray-500" data-currency-code>{{ $initialCurrency }}</span>
                                </div>
                                {{-- What Akluma understood, in the page's format; resources/js/amount-input.js fills it (#1139) --}}
                                <p data-amount-echo-for="classic_target" data-currency="{{ $initialCurrency }}" class="mt-1 hidden text-base font-semibold text-blue-900" aria-live="polite"></p>
                                <x-input-error :messages="$errors->get('classic_target')" class="mt-2" />
                            </div>

                            {{--
                                A phone's date picker has no Clear button, so "Remove date" under the
                                field empties it (#1116). It shows only while the field holds a date,
                                and pageshow re-reads a date the browser restores after Back.
                            --}}
                            <div x-data="{ hasDate: @js(filled(old('classic_target_date'))) }"
                                 @pageshow.window="hasDate = $refs.targetDateInput.value !== ''">
                                <div class="flex items-center">
                                    <x-input-label for="classic_target_date" class="text-gray-700" :value="__('classic_target_date_label')" />
                                    <x-info-tooltip class="inline-block ml-1" icon-class="text-gray-600 hover:text-gray-800"
                                                    bubble-class="w-48 px-3" edge-aware :text="__('classic_target_date_tooltip')" />
                                </div>
                                <div class="relative mt-1.5 w-full sm:w-64">
                                    <input type="date" id="classic_target_date" name="classic_target_date" x-ref="targetDateInput"
                                           @input="hasDate = $el.value !== ''"
                                           @change="hasDate = $el.value !== ''"
                                           class="block w-full border-gray-300 rounded-md shadow-xs focus:border-indigo-500 focus:ring-indigo-500 pointer-coarse:pr-10 pointer-coarse:[&::-webkit-calendar-picker-indicator]:opacity-0"
                                           @if($minTargetDate) min="{{ $minTargetDate }}" @endif
                                           value="{{ old('classic_target_date') }}" />
                                    <x-date-input-icon />
                                </div>
                                <button type="button" x-show="hasDate" x-cloak
                                        @click="$refs.targetDateInput.value = ''; hasDate = false"
                                        class="py-2 text-sm text-indigo-600 hover:text-indigo-800 underline cursor-pointer">
                                    {{ __('classic_target_date_remove') }}
                                </button>
                                <x-input-error :messages="$errors->get('classic_target_date')" class="mt-2" />
                            </div>

                            <input type="hidden" name="timezone" value="" data-browser-timezone />
                        </div>

                        {{-- Savings reminder (optional, #680) --}}
                        <div class="mb-8">
                            @include('partials.classic-reminder-fields', [
                                'reminder' => [
                                    'enabled' => old('classic_reminder_enabled') === '1',
                                    'amount' => old('classic_reminder_amount'),
                                    'frequency' => old('classic_reminder_frequency'),
                                    'weekday' => old('classic_reminder_weekday'),
                                    'day_of_month' => old('classic_reminder_day_of_month'),
                                ],
                                'currency' => $initialCurrency,
                                'heading' => __('classic_reminder_label'),
                                'headingClass' => 'block font-semibold text-sm text-gray-900',
                                'showProjection' => true,
                            ])
                        </div>
                        {{--
                            Link and details (optional), folded under "More details" because few
                            savers fill them (#680). They open by themselves when the form comes back
                            with a value or an error in either. Their labels are classic-only keys,
                            since the scheduled step 1 numbers its own "3. Link" and "4. Details".
                        --}}
                        <div x-data="{ moreDetailsOpen: @js(filled(old('link')) || filled(old('details')) || $errors->hasAny(['link', 'details'])) }" class="mb-8">
                            <button type="button" @click="moreDetailsOpen = !moreDetailsOpen" :aria-expanded="moreDetailsOpen ? 'true' : 'false'"
                                    class="flex items-center gap-1 text-sm font-semibold text-indigo-600 hover:text-indigo-800 cursor-pointer">
                                {{ __('classic_more_details') }}
                                <svg class="h-4 w-4 transition-transform duration-200" :class="moreDetailsOpen ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                                </svg>
                            </button>
                            <div x-show="moreDetailsOpen" x-cloak class="mt-6">
                                {{-- Link (optional) --}}
                                <div class="mb-8">
                                    <x-input-label for="link" class="font-semibold text-gray-900">
                                        {{ __('classic_link_label') }}
                                    </x-input-label>
                                    <div class="flex flex-col md:flex-row gap-4 mt-2">
                                        <div class="grow">
                                            <x-text-input
                                                id="link"
                                                name="link"
                                                type="url"
                                                class="mt-1 block w-full"
                                                maxlength="255"
                                                :value="old('link')"
                                                placeholder="{{ __('step1_link_placeholder') }}"
                                            />
                                            <p id="link-count" class="text-gray-400 text-xs mt-1">0 / 255</p>
                                            <x-input-error :messages="$errors->get('link')" class="mt-2" />
                                        </div>

                                        <div class="w-full md:w-48 mt-1">
                                            <div class="aspect-square h-32 md:aspect-auto md:h-48 relative overflow-hidden rounded-lg shadow-xs bg-gray-50">
                                                <div
                                                    id="preview-loading"
                                                    class="absolute inset-0 bg-white/80 flex items-center justify-center opacity-0 invisible transition-all duration-300 z-20"
                                                >
                                                    <div class="animate-spin rounded-full h-8 w-8 border-4 border-indigo-500 border-t-transparent"></div>
                                                </div>

                                                <div
                                                    id="preview-error"
                                                    class="absolute inset-0 bg-white/80 flex items-center justify-center opacity-0 invisible transition-all duration-300 z-20"
                                                >
                                                    <span class="text-red-500 text-sm px-4 text-center">
                                                        {{ __('Could not load image preview') }}
                                                    </span>
                                                </div>

                                                <div class="relative w-full h-full">
                                                    <img
                                                        id="preview-image-current"
                                                        src="{{ asset('images/default_piggy_bank.png') }}"
                                                        alt="Current preview"
                                                        class="absolute inset-0 w-full h-full object-contain transition-opacity duration-500"
                                                    />
                                                    <img
                                                        id="preview-image-next"
                                                        src="{{ asset('images/default_piggy_bank.png') }}"
                                                        alt="Next preview"
                                                        class="absolute inset-0 w-full h-full object-contain opacity-0 transition-opacity duration-500"
                                                    />
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                {{-- Details (optional) --}}
                                <div>
                                    <x-input-label for="details" class="font-semibold text-gray-900">
                                        {{ __('classic_details_label') }}
                                    </x-input-label>
                                    <textarea
                                        id="details"
                                        name="details"
                                        rows="4"
                                        maxlength="5000"
                                        class="mt-2 block w-full rounded-md shadow-xs border-gray-300 focus:ring-3 focus:ring-opacity-50"
                                        placeholder="{{ __('classic_form_details_placeholder') }}"
                                    >{{ old('details') }}</textarea>
                                    <p id="details-count" class="text-gray-400 text-xs mt-1">0 / 5000</p>
                                    <x-input-error :messages="$errors->get('details')" class="mt-2" />
                                </div>
                            </div>
                        </div>
                    </form>

                    {{-- Max active PBs check --}}
                    @auth
                        @if($activePiggyBanksCount >= $maxActivePiggyBanks)
                            <div class="mb-6 w-full rounded-md bg-yellow-50 p-4 text-sm text-yellow-800 shadow-md border border-yellow-200">
                                {{ __("You've reached the maximum limit of :limit active or paused piggy banks. To create this piggy bank, you can either save it as a draft using the 'Save as Draft' button above, or ", ['limit' => $maxActivePiggyBanks]) }}
                                <a href="{{ localizedRoute('localized.piggy-banks.index') }}" class="underline font-medium">{{ __('cancel some of your active or paused piggy banks') }}</a>.
                            </div>
                        @endif
                    @endauth

                    @auth
                        <p class="text-sm text-gray-500 mt-6">
                            {{ __('classic_switch_to_scheduled_hint') }}
                            <a href="{{ localizedRoute('localized.create-piggy-bank.clear-preference') }}"
                               class="text-indigo-600 hover:text-indigo-800 underline">
                                {{ __('classic_switch_to_scheduled_link') }}
                            </a>
                        </p>
                    @endauth

                    {{-- Action Buttons. They stay disabled while a switched-on reminder (#680) lacks its amount or day, and the line above them says which. --}}
                    <div x-data="{
                            reminderMissing: null,
                            missingMessages: @js([
                                'both' => __('classic_reminder_missing_both'),
                                'amount' => __('classic_reminder_missing_amount'),
                                'day' => __('classic_reminder_missing_day'),
                                'over_target' => __('classic_reminder_fix_over_target'),
                            ]),
                            get reminderBlocked() { return this.reminderMissing !== null },
                         }"
                         @reminder-missing.window="reminderMissing = $event.detail.missing">
                    <p x-show="reminderBlocked" x-cloak x-text="missingMessages[reminderMissing]" class="text-sm text-gray-500 mt-6"></p>
                    <div class="flex flex-col items-center sm:items-start space-y-4 sm:flex-row sm:justify-between sm:space-y-0 mt-6">
                        <div x-data="{ showConfirmCancel: false }">
                            <x-danger-button @click="showConfirmCancel = true" class="w-[200px] sm:w-auto justify-center sm:justify-start cursor-pointer">
                                {{ __('Cancel') }}
                            </x-danger-button>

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

                        @auth
                            <x-primary-button
                                form="classicForm"
                                type="submit"
                                class="w-[200px] sm:w-auto justify-center sm:justify-start cursor-pointer disabled:opacity-25"
                                :disabled="$activePiggyBanksCount >= $maxActivePiggyBanks"
                                x-bind:disabled="reminderBlocked || {{ $activePiggyBanksCount >= $maxActivePiggyBanks ? 'true' : 'false' }}"
                            >
                                {{ __('Create Piggy Bank') }}
                            </x-primary-button>
                        @endauth

                        @guest
                            {{-- The buttons and the note stack as one column, so the note stays under them on desktop (#837) --}}
                            <div class="flex flex-col items-center sm:items-end gap-3">
                                <div class="flex flex-col sm:flex-row gap-3">
                                    <form method="POST" action="{{ localizedRoute('localized.create-piggy-bank.classic.stash') }}">
                                        @csrf
                                        <input type="hidden" name="redirect_to" value="login">
                                        <input type="hidden" name="name" id="stash_name_login">
                                        <input type="hidden" name="currency" id="stash_currency_login">
                                        <input type="hidden" name="link" id="stash_link_login">
                                        <input type="hidden" name="details" id="stash_details_login">
                                        <input type="hidden" name="classic_target" id="stash_classic_target_login">
                                        <input type="hidden" name="classic_target_date" id="stash_classic_target_date_login">
                                        <input type="hidden" name="timezone" value="" data-browser-timezone>
                                        <input type="hidden" name="classic_reminder_enabled" id="stash_classic_reminder_enabled_login">
                                        <input type="hidden" name="classic_reminder_amount" id="stash_classic_reminder_amount_login">
                                        <input type="hidden" name="classic_reminder_frequency" id="stash_classic_reminder_frequency_login">
                                        <input type="hidden" name="classic_reminder_weekday" id="stash_classic_reminder_weekday_login">
                                        <input type="hidden" name="classic_reminder_day_of_month" id="stash_classic_reminder_day_of_month_login">
                                        <x-secondary-button type="submit" onclick="syncStashFields('login')" x-bind:disabled="reminderBlocked" class="w-[200px] sm:w-auto justify-center sm:justify-start cursor-pointer disabled:opacity-25 disabled:cursor-not-allowed">
                                            {{ __('Log in to create') }}
                                        </x-secondary-button>
                                    </form>

                                    <form method="POST" action="{{ localizedRoute('localized.create-piggy-bank.classic.stash') }}">
                                        @csrf
                                        <input type="hidden" name="redirect_to" value="register">
                                        <input type="hidden" name="name" id="stash_name_register">
                                        <input type="hidden" name="currency" id="stash_currency_register">
                                        <input type="hidden" name="link" id="stash_link_register">
                                        <input type="hidden" name="details" id="stash_details_register">
                                        <input type="hidden" name="classic_target" id="stash_classic_target_register">
                                        <input type="hidden" name="classic_target_date" id="stash_classic_target_date_register">
                                        <input type="hidden" name="timezone" value="" data-browser-timezone>
                                        <input type="hidden" name="classic_reminder_enabled" id="stash_classic_reminder_enabled_register">
                                        <input type="hidden" name="classic_reminder_amount" id="stash_classic_reminder_amount_register">
                                        <input type="hidden" name="classic_reminder_frequency" id="stash_classic_reminder_frequency_register">
                                        <input type="hidden" name="classic_reminder_weekday" id="stash_classic_reminder_weekday_register">
                                        <input type="hidden" name="classic_reminder_day_of_month" id="stash_classic_reminder_day_of_month_register">
                                        <x-primary-button type="submit" onclick="syncStashFields('register')" x-bind:disabled="reminderBlocked" class="w-[200px] sm:w-auto justify-center sm:justify-start cursor-pointer disabled:opacity-25 disabled:cursor-not-allowed">
                                            {{ __('Sign up to create') }}
                                        </x-primary-button>
                                    </form>
                                </div>
                                <p class="max-w-sm text-sm text-gray-600 flex items-center gap-1.5">
                                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                    </svg>
                                    <span>{{ __('classic_form_guest_buttons_note') }}</span>
                                </p>
                            </div>
                        @endguest
                    </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <script>
        function syncStashFields(target) {
            document.getElementById('stash_name_' + target).value = document.getElementById('name').value;
            document.getElementById('stash_currency_' + target).value = document.getElementById('currency').value;
            document.getElementById('stash_link_' + target).value = document.getElementById('link').value;
            document.getElementById('stash_details_' + target).value = document.getElementById('details').value;
            document.getElementById('stash_classic_target_' + target).value = document.getElementById('classic_target').value;
            document.getElementById('stash_classic_target_date_' + target).value = document.getElementById('classic_target_date').value;
            ['classic_reminder_enabled', 'classic_reminder_amount', 'classic_reminder_frequency', 'classic_reminder_weekday', 'classic_reminder_day_of_month'].forEach(function (field) {
                document.getElementById('stash_' + field + '_' + target).value = document.querySelector('#classicForm [name="' + field + '"]').value;
            });
        }

        document.addEventListener('DOMContentLoaded', function() {
            // The browser timezone decides a guest's today for the date to aim for (#1104)
            document.querySelectorAll('[data-browser-timezone]').forEach(function (input) {
                input.value = Intl.DateTimeFormat().resolvedOptions().timeZone;
            });

            // The amount fields follow the currency (#680): whole numbers for a zero-decimal
            // currency, a dropped decimal part when the saver switches to one, and the code
            // beside each field. The picker's currency-picked event carries { code, decimals, note }.
            function applyCurrency(currency) {
                const decimals = currency.decimals ? '1' : '0';
                document.querySelectorAll('#classicForm [data-amount-input]').forEach(function (input) {
                    input.dataset.decimals = decimals;
                    input.inputMode = decimals === '1' ? 'decimal' : 'numeric';
                    if (decimals === '0' && input.value.indexOf('.') > -1) {
                        input.value = input.value.split('.')[0];
                        input.dispatchEvent(new Event('input'));
                    }
                });
                document.querySelectorAll('#classicForm [data-currency-code]').forEach(function (code) {
                    code.textContent = currency.code;
                });
                // The echo under each amount field is written in the new currency (#1139)
                document.querySelectorAll('#classicForm [data-amount-echo-for]').forEach(function (line) {
                    line.dataset.currency = currency.code;
                });
                window.dispatchEvent(new Event('amount-echo-refresh'));
                document.querySelectorAll('#classicForm [data-decimals-note]').forEach(function (note) {
                    note.textContent = currency.note;
                    note.classList.toggle('hidden', currency.note === '');
                });
                window.dispatchEvent(new CustomEvent('currency-changed', { detail: { currency: currency.code } }));
            }
            document.getElementById('classicForm').addEventListener('currency-picked', function (event) {
                applyCurrency(event.detail);
            });
            applyCurrency(@js([
                'code' => $initialCurrency,
                'decimals' => \App\Helpers\CurrencyHelper::hasDecimalPlaces($initialCurrency),
                'note' => \App\Helpers\CurrencyHelper::decimalsNote($initialCurrency) ?? '',
            ]));

            // Character counters
            [
                { id: 'name', max: 255 },
                { id: 'link', max: 255 },
                { id: 'details', max: 5000 },
            ].forEach(function(field) {
                const input = document.getElementById(field.id);
                const counter = document.getElementById(field.id + '-count');
                if (input && counter) {
                    counter.textContent = input.value.length + ' / ' + field.max;
                    input.addEventListener('input', function() {
                        counter.textContent = this.value.length + ' / ' + field.max;
                    });
                }
            });

            // Link preview
            const linkInput = document.getElementById('link');
            const currentImage = document.getElementById('preview-image-current');
            const nextImage = document.getElementById('preview-image-next');
            const loadingElement = document.getElementById('preview-loading');
            const errorElement = document.getElementById('preview-error');
            const defaultImage = '{{ asset("images/default_piggy_bank.png") }}';
            let debounceTimer;

            function showLoading() {
                if (loadingElement) loadingElement.classList.remove('opacity-0', 'invisible');
                if (currentImage) currentImage.classList.add('opacity-50');
                if (nextImage) nextImage.classList.add('opacity-0');
                if (errorElement) errorElement.classList.add('opacity-0', 'invisible');
            }

            function hideLoading() {
                if (loadingElement) loadingElement.classList.add('opacity-0', 'invisible');
                if (currentImage) currentImage.classList.remove('opacity-50');
            }

            function showError() {
                if (errorElement) errorElement.classList.remove('opacity-0', 'invisible');
            }

            function hideError() {
                if (errorElement) errorElement.classList.add('opacity-0', 'invisible');
            }

            function updatePreviewImage(newImageUrl) {
                const tempImage = new Image();
                tempImage.onload = function() {
                    if (nextImage) {
                        nextImage.src = newImageUrl;
                        nextImage.classList.remove('opacity-0');
                        if (currentImage) currentImage.classList.add('opacity-0');
                    }
                    setTimeout(function() {
                        if (currentImage) {
                            currentImage.src = newImageUrl;
                            currentImage.classList.remove('opacity-0');
                        }
                        if (nextImage) nextImage.classList.add('opacity-0');
                        hideLoading();
                        hideError();
                    }, 500);
                };
                tempImage.onerror = function() {
                    showError();
                    hideLoading();
                };
                tempImage.src = newImageUrl;
            }

            if (linkInput) {
                linkInput.addEventListener('input', function() {
                    clearTimeout(debounceTimer);
                    const url = this.value.trim();

                    if (!url) {
                        hideLoading();
                        hideError();
                        if (currentImage) currentImage.src = defaultImage;
                        if (nextImage) nextImage.src = defaultImage;
                        return;
                    }

                    showLoading();

                    debounceTimer = setTimeout(function() {
                        fetch('/api/create-piggy-bank/link-preview', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                            },
                            body: JSON.stringify({ url: url })
                        })
                        .then(function(response) {
                            if (!response.ok) throw new Error('Network response was not ok');
                            return response.json();
                        })
                        .then(function(data) {
                            if (data.preview && data.preview.image) {
                                updatePreviewImage(data.preview.image);
                            } else {
                                throw new Error('No preview image available');
                            }
                        })
                        .catch(function() {
                            showError();
                            updatePreviewImage(defaultImage);
                        });
                    }, 500);
                });
            }
        });
    </script>
</x-app-layout>

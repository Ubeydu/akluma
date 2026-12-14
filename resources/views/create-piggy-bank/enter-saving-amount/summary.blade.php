@php use Brick\Money\Money; @endphp
<x-app-layout>
    {{--    @if(request()->has('debug')) @dump(session()->all()) @endif--}}
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-900 leading-tight">
            {{ __('Create Piggy Bank') }}
        </h2>
    </x-slot>

    <div class="py-4 px-4">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-xs rounded-lg">
                <div class="py-6 px-8">
                    <h1 class="text-2xl font-semibold mb-6">{{ __('Summary') }}</h1>

                    @if(session(\App\Http\Controllers\PiggyBankCreateController::PLAN_NOTICE_SESSION_KEY))
                        <div class="mb-6 bg-blue-50 border-l-4 border-blue-400 p-3 rounded-sm">
                            <p class="text-sm text-blue-800">{{ session(\App\Http\Controllers\PiggyBankCreateController::PLAN_NOTICE_SESSION_KEY) }}</p>
                        </div>
                    @endif

                    @guest
                        <div class="mb-6 w-full rounded-md bg-blue-50 p-4 text-sm text-blue-800 shadow-md border border-blue-200">
                            {{ __('scheduled_summary_guest_banner') }}
                        </div>
                    @endguest

                    <!-- Piggy Bank Information Section -->
                    <div class="mb-8">
                        <h2 class="text-lg font-medium text-gray-900 mb-4">{{ __('Piggy Bank Details') }}</h2>
                        <!-- This grid will only contain the basic info and image -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div class="space-y-4">
                                <div>
                                    <h3 class="text-sm font-medium text-gray-500">{{ __('Piggy Bank Name') }}</h3>
                                    <p class="mt-1 text-base text-gray-900">{{ $summary['pick_date_step1']['name'] }}</p>
                                </div>

                                <div>
                                    <h3 class="text-sm font-medium text-gray-500">{{ __('Saving Goal Amount') }}</h3>
                                    <p class="mt-1 text-base text-gray-900">
                                        {{ isset($summary['pick_date_step1']['price']) ? $summary['pick_date_step1']['price']->formatToLocale(App::getLocale()) : '-' }}
                                    </p>
                                </div>

                                <div>
                                    <h3 class="text-sm font-medium text-gray-500">{{ __('Starting Amount') }}</h3>
                                    <p class="mt-1 text-base text-gray-900">
                                        {{ isset($summary['pick_date_step1']['starting_amount']) ? $summary['pick_date_step1']['starting_amount']->formatToLocale(App::getLocale()) : '-' }}
                                    </p>
                                </div>
                            </div>

                            <div class="w-48 mx-auto mt-1">
                                <div class="aspect-square h-32 md:aspect-auto md:h-32 relative overflow-hidden rounded-lg shadow-xs bg-gray-50 mx-auto">
                                    <div class="relative w-full h-full">
                                        @php
                                            $previewImage = $summary['pick_date_step1']['preview']['image'] ?? null;
                                            $imageUrl = $previewImage ?: asset('images/default_piggy_bank.png');
                                        @endphp
                                        <img
                                            src="{{ $summary['pick_date_step1']['preview']['image'] ?? asset('images/default_piggy_bank.png') }}"
                                            alt="{{ $summary['pick_date_step1']['name'] }}"
                                            class="absolute inset-0 w-full h-full object-contain"
                                        />
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Moved outside the grid -->
                        <div class="space-y-4 mt-6">
                            <div>
                                <h3 class="text-sm font-medium text-gray-500">{{ __('Link') }}</h3>
                                @if(isset($summary['pick_date_step1']['link']))
                                    <a href="{{ $summary['pick_date_step1']['link'] }}" target="_blank" class="mt-1 text-base text-blue-600 hover:text-blue-800 break-all">{{ $summary['pick_date_step1']['link'] }}</a>
                                @else
                                    <p class="mt-1 text-base text-gray-900">-</p>
                                @endif
                            </div>

                            <div>
                                <h3 class="text-sm font-medium text-gray-500">{{ __('Details') }}</h3>
                                <p class="mt-1 text-base text-gray-900">{{ $summary['pick_date_step1']['details'] ?? '-' }}</p>
                            </div>
                        </div>
                    </div>


                    <!-- Savings Plan Section -->
                    <div class="mb-8">
                        {{--                        <h2 class="text-lg font-medium text-gray-900 mb-4">{{ __('Savings Plan') }}</h2>--}}
                        <div class="space-y-4">
                            <div>
                                <h3 class="text-sm font-medium text-gray-500">{{ __('Saving Frequency') }}</h3>
                                <p class="mt-1 text-base text-gray-900">
                                    {{ ucfirst(__(strtolower($summary['enter_saving_amount_step3']['selected_frequency']))) }}
                                </p>
                            </div>

                            <div>
                                <h3 class="text-sm font-medium text-gray-500">{{ __('Target Date') }}</h3>
                                @php
                                    // Written from the raw date with the month in letters, as the pick-date
                                    // summary does, so a draft saved with a numeric string reads the same (#233)
                                    $targetDateOption = $summary['enter_saving_amount_step3']['target_dates'][$summary['enter_saving_amount_step3']['selected_frequency']];
                                @endphp
                                <p class="mt-1 text-base text-gray-900">{{ isset($targetDateOption['target_date_raw'])
                                    ? \Carbon\Carbon::createFromFormat('Y-m-d', $targetDateOption['target_date_raw'])->locale(App::getLocale())->isoFormat('LL')
                                    : $targetDateOption['target_date'] }}</p>
                            </div>

                            @if($dateMessage || $firstSavingIsToday)
                                <div class="bg-blue-50 border-l-4 border-blue-400 p-4 flex flex-col gap-2">
                                    @if($dateMessage)
                                        <p class="text-blue-700">{{ $dateMessage }}</p>
                                    @endif
                                    {{-- A first saving on the saver's today gets no reminder email (#962) --}}
                                    @if($firstSavingIsToday)
                                        <p class="text-blue-700">{{ __('first_saving_today_summary_no_reminder') }}</p>
                                    @endif
                                </div>
                            @endif

                            @if(isset($summary['enter_saving_amount_step3']['target_dates'][$summary['enter_saving_amount_step3']['selected_frequency']]['message']))
                                <div>
                                    <h3 class="text-sm font-medium text-gray-500">{{ __('Additional Information') }}</h3>
                                    <p class="mt-1 text-base text-gray-900">{{ $summary['enter_saving_amount_step3']['target_dates'][$summary['enter_saving_amount_step3']['selected_frequency']]['message'] }}</p>
                                </div>
                            @endif
                        </div>
                    </div>


                    <!-- Financial Summary Section -->
                    <div class="mb-8">
                        <h2 class="text-lg font-medium text-gray-900 mb-4">{{ __('Financial Summary') }}</h2>
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">

                            <div class="bg-gray-50 rounded-lg p-4">
                                <h3 class="text-sm font-medium text-gray-500">{{ __('Target Amount') }}</h3>
                                <p class="mt-1 text-lg font-semibold text-gray-900">
                                    @php
                                        $startingAmount = session('pick_date_step1.starting_amount');
                                        if ($startingAmount && !$startingAmount->isZero()) {
                                            $price = session('pick_date_step1.price');
                                            $targetAmount = $price->minus($startingAmount);
                                        } else {
                                            $targetAmount = session('pick_date_step1.price');
                                        }
                                    @endphp
                                    {{ $targetAmount ? $targetAmount->formatToLocale(App::getLocale()) : '-' }}
                                </p>
                            </div>

                            {{-- Only a draft saved before #1079 still overshoots its target --}}
                            @if ($extraSavings?->isPositive())
                            <div class="bg-gray-50 rounded-lg p-4">
                                <h3 class="text-sm font-medium text-gray-500 flex items-center gap-1">
                                    {{ __('Extra Savings') }}
                                    <x-info-tooltip bubble-class="w-64 px-4 -translate-x-1/2 left-1/2" :text="__('Extra Savings Tooltip Info For Enter Saving Amount Strategy')" />
                                </h3>
                                <p class="mt-1 text-lg font-semibold text-gray-900">
                                    {{ $extraSavings ? $extraSavings->formatToLocale(App::getLocale()) : '-' }}
                                </p>
                            </div>
                            @endif



                            <div class="bg-gray-50 rounded-lg p-4">
                                <h3 class="text-sm font-medium text-gray-500">{{ __('Total Savings') }}</h3>
                                <p class="mt-1 text-lg font-semibold text-gray-900">
                                    {{ $summary['enter_saving_amount_step3']['target_dates'][$summary['enter_saving_amount_step3']['selected_frequency']]['total_amount']['formatted_value'] ?? '-' }}
                                </p>
                            </div>

                            @if ($incomeShareText)
                                <div class="bg-gray-50 rounded-lg p-4">
                                    <h3 class="text-sm font-medium text-gray-500">{{ $incomeShareLabel }}</h3>
                                    <p class="mt-1 text-lg font-semibold text-gray-900">{{ $incomeShareText }}</p>
                                </div>
                            @endif

                        </div>

                        @if ($incomeShareWarning)
                            {{-- Carries an anchor built in PHP from a config key, so the unescaped echo is safe --}}
                            <div class="bg-blue-50 border-l-4 border-blue-400 p-4 mt-6">
                                <p class="text-sm text-blue-700">{!! $incomeShareWarning !!}</p>
                            </div>
                        @endif
                    </div>

                    <!-- Payment Schedule Section -->
                    @if(isset($paymentSchedule) && count($paymentSchedule) > 0)
                        <div class="mb-8">
                            <h2 class="text-lg font-medium text-gray-900 mb-4">{{ __('Saving Schedule') }}</h2>
                            <div class="overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                    <tr>
                                        <th scope="col" class="px-1 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider whitespace-nowrap">
                                            {{ __('Saving #') }}
                                        </th>
                                        <th scope="col" class="px-2 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            {{ __('Date') }}
                                        </th>
                                        <th scope="col" class="px-2 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            {{ __('Amount') }}
                                        </th>
                                    </tr>
                                    </thead>
                                    <tbody class="bg-white divide-y divide-gray-200">
                                    @foreach($paymentSchedule as $payment)
                                        <tr>
                                            <td class="px-1 py-4 whitespace-normal text-sm font-medium text-gray-900">
                                                {{ $payment['payment_number'] ?? '-' }}
                                            </td>
                                            <td class="px-2 py-4 whitespace-nowrap text-sm text-gray-500">
                                                {{ $payment['formatted_date'] ?? '-' }}
                                                @if(! empty($payment['date']))
                                                    <span class="block text-xs text-gray-400">{{ \Carbon\Carbon::parse($payment['date'])->locale(App::getLocale())->translatedFormat('l') }}</span>
                                                @endif
                                            </td>
                                            <td class="px-2 py-4 whitespace-nowrap text-sm text-gray-900">
                                                {{ $payment['amount']->formatToLocale(App::getLocale()) ?? '-' }}
                                            </td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif


                    <div class="bg-gray-100 rounded-lg p-4 border-2 border-gray-800 shadow-md">
                        <h3 class="text-sm font-medium text-gray-500">{{ __('Planned Final Total') }}</h3>
                        <p class="mt-1 text-xl font-bold text-gray-900">
                            {{ $plannedFinalTotal ? $plannedFinalTotal->formatToLocale(App::getLocale()) : '-' }}
                        </p>
                    </div>



                    <!-- Action Buttons - All in one row -->
                    <div class="flex flex-col sm:flex-row sm:justify-between items-center gap-4 mt-8">

                        <!-- Cancel button with confirmation dialog -->
                        <div x-data="{ showConfirmCancel: false }">
                            <x-danger-button
                                @click="showConfirmCancel = true"
                                class="w-[200px] sm:w-auto justify-center"
                            >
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
                                            <x-danger-button type="submit" class="w-[200px] sm:w-auto justify-center">
                                                {{ __('Yes, cancel') }}
                                            </x-danger-button>
                                        </form>

                                        <x-secondary-button
                                            @click="showConfirmCancel = false"
                                            class="w-[200px] sm:w-auto justify-center"
                                        >
                                            {{ __('No, continue') }}
                                        </x-secondary-button>
                                    </div>
                                </x-slot:actions>
                            </x-confirmation-dialog>
                        </div>

                        <!-- Right side buttons -->
                        <div class="flex flex-col sm:flex-row items-center gap-3">
                            <x-secondary-button type="button" class="w-[200px] sm:w-auto justify-center" onclick="window.location='{{ localizedRoute('localized.create-piggy-bank.enter-saving-amount.step-3') }}'">
                                {{ __('Previous') }}
                            </x-secondary-button>

                            @auth
                                    <!-- Save as Draft Button -->
                                    <form method="POST" action="{{ localizedRoute('localized.draft-piggy-banks.store') }}">
                                        @csrf
                                        <x-secondary-button type="submit" class="w-[200px] sm:w-auto justify-center">
                                            {{ __('Save as Draft') }}
                                        </x-secondary-button>
                                    </form>

                                    <!-- Create Button -->
                                    <form method="POST" action="{{ localizedRoute('localized.create-piggy-bank.enter-saving-amount.store') }}">
                                        @csrf
                                        @if($activePiggyBanksCount >= $maxActivePiggyBanks)
                                            <x-primary-button type="button" disabled class="w-[200px] sm:w-auto justify-center opacity-50 cursor-not-allowed">
                                                {{ __('Create Piggy Bank') }}
                                            </x-primary-button>
                                        @else
                                            <x-primary-button type="submit" class="w-[200px] sm:w-auto justify-center">
                                                {{ __('Create Piggy Bank') }}
                                            </x-primary-button>
                                        @endif
                                    </form>
                            @else
                                {{-- Guest: sign in first, then come back to this summary to create it (#565) --}}
                                <form method="POST" action="{{ localizedRoute('localized.create-piggy-bank.scheduled.stash') }}">
                                    @csrf
                                    <input type="hidden" name="redirect_to" value="login">
                                    <x-secondary-button type="submit" class="w-[200px] sm:w-auto justify-center">
                                        {{ __('Log in to create') }}
                                    </x-secondary-button>
                                </form>

                                <form method="POST" action="{{ localizedRoute('localized.create-piggy-bank.scheduled.stash') }}">
                                    @csrf
                                    <input type="hidden" name="redirect_to" value="register">
                                    <x-primary-button type="submit" class="w-[200px] sm:w-auto justify-center">
                                        {{ __('Sign up to create') }}
                                    </x-primary-button>
                                </form>
                            @endauth
                        </div>
                    </div>

                    {{-- Guest: the draft option, below the sign-in buttons (#565) --}}
                    @guest
                        <p class="mt-4 text-sm text-gray-600 flex items-center justify-center sm:justify-end gap-1.5">
                            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                            </svg>
                            <span>{!! __('scheduled_summary_guest_buttons_note', ['button' => '<strong class="font-semibold">'.e(__('Create Piggy Bank')).'</strong>']) !!}</span>
                        </p>
                        {{-- The later option: an email draft any device can pick up, folded behind a link (#837) --}}
                        <div x-data="{ showDraft: {{ old('email') || $errors->has('email') ? 'true' : 'false' }} }" class="mt-6 rounded-md border border-gray-200 bg-gray-50">
                            <button type="button" x-on:click="showDraft = ! showDraft" x-bind:aria-expanded="showDraft ? 'true' : 'false'" class="w-full flex items-center justify-between gap-3 p-4 text-left rounded-md cursor-pointer hover:bg-gray-100 active:bg-gray-100">
                                <span>
                                    <span class="block text-base font-medium text-indigo-700">{{ __('scheduled_summary_guest_later_link') }}</span>
                                    <span class="block text-sm text-gray-600">{{ __('scheduled_summary_guest_later_action') }}</span>
                                </span>
                                <svg class="w-5 h-5 shrink-0 text-indigo-700 transition-transform" x-bind:class="showDraft ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                                </svg>
                            </button>
                            <div x-show="showDraft" x-cloak class="px-4 pb-4">
                                <p class="text-base text-gray-600 mb-3 flex items-center gap-1.5">
                                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                                    </svg>
                                    {{ __('guest_draft_save_description') }}
                                </p>
                                <form method="POST" action="{{ localizedRoute('localized.draft-piggy-banks.guest-store') }}" class="flex flex-col sm:flex-row items-center gap-3">
                                    @csrf
                                    <x-text-input
                                        type="email"
                                        name="email"
                                        required
                                        placeholder="{{ __('Enter your email') }}"
                                        class="w-full sm:w-64 h-[34px]"
                                    />
                                    @error('email')
                                    <p class="text-red-500 text-sm mt-1">{{ $message }}</p>
                                    @enderror
                                    <x-secondary-button type="submit" class="w-[200px] sm:w-auto justify-center">
                                        {{ __('Save as Draft') }}
                                    </x-secondary-button>
                                </form>
                            </div>
                        </div>
                    @endguest

                    <!-- Maximum piggy banks limit warning -->
                    @auth
                        @if($activePiggyBanksCount >= $maxActivePiggyBanks)
                            <div class="bg-blue-50 p-4 rounded-lg border-l-4 border-blue-400 mt-6">
                                <div class="flex items-start">
                                    <div class="shrink-0">
                                        <svg class="h-6 w-6 text-blue-400" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                            <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd" />
                                        </svg>
                                    </div>
                                    <div class="ml-3 flex-1">
                                        <p class="text-sm text-blue-800">
                                            {{ __("You've reached the maximum limit of :limit active or paused piggy banks. To create this piggy bank, you can either save it as a draft using the 'Save as Draft' button above, or ", ['limit' => $maxActivePiggyBanks]) }}
                                            <a href="{{ localizedRoute('localized.piggy-banks.index') }}" class="font-medium underline hover:text-blue-900">
                                                {{ __('cancel some of your active or paused piggy banks') }}
                                            </a>.
                                        </p>
                                    </div>
                                </div>
                            </div>
                        @endif
                    @endauth

                </div>
            </div>
        </div>
    </div>
</x-app-layout>
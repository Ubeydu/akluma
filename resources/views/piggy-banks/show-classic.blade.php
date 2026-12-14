<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-900 leading-tight">
                {{ __('Piggy Bank Details') }}
            </h2>
            <div class="flex space-x-3">
                <a href="{{ localizedRoute('localized.piggy-banks.index') }}"
                   class="bg-blue-600 hover:bg-blue-700 text-white font-medium py-2 px-4 rounded-md text-center inline-block">
                    {{ __('Back to Piggy Banks') }}
                </a>
            </div>
        </div>
    </x-slot>

    <div class="py-4 px-4">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-xs rounded-lg">
                <div class="py-6 px-8">
                    <div class="mb-4">
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="font-semibold text-lg text-gray-900 leading-tight">{{ $piggyBank->name }}</h1>
                            <x-piggy-bank-type-badge :type="$piggyBank->type" />
                        @if($piggyBank->isShared())
                            <x-piggy-bank-shared-badge />
                        @endif
                        </div>

                        {{--
                            The date to aim for (#1104), under the name in quiet grey, with the
                            days left counted in the viewer's timezone. On a done or cancelled
                            piggy bank the date stands alone. Once the date has passed on an
                            active piggy bank, the line below the name block takes this one's
                            place. Nothing here follows a money move, so it needs no JavaScript.
                        --}}
                        @php
                            $targetDatePassed = $piggyBank->status === 'active'
                                && $piggyBank->targetDatePassed(auth()->user()->timezone);
                        @endphp
                        @if($piggyBank->hasTargetDate() && ! $targetDatePassed)
                            @php
                                $targetDateDaysLeft = in_array($piggyBank->status, ['done', 'cancelled'])
                                    ? null
                                    : $piggyBank->targetDateDaysLeft(auth()->user()->timezone);
                                $targetDateLeftText = match (true) {
                                    $targetDateDaysLeft === null => null,
                                    $targetDateDaysLeft === 0 => __('classic_target_date_today'),
                                    $targetDateDaysLeft === 1 => __('classic_target_date_days_left_one'),
                                    default => __('classic_target_date_days_left_many', ['count' => $targetDateDaysLeft]),
                                };
                                $targetDateLine = __('classic_target_date_page_line', ['date' => $piggyBank->classic_target_date->translatedFormat('j F Y')]);
                            @endphp
                            <p id="classic-target-date-line" class="mt-1.5 flex items-center gap-1.5 text-sm text-gray-600">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="size-4 shrink-0 text-gray-500" aria-hidden="true">
                                    <rect x="3" y="5" width="18" height="16" rx="2"></rect>
                                    <path d="M3 10h18M8 3v4M16 3v4"></path>
                                </svg>
                                <span>{{ $targetDateLeftText === null ? $targetDateLine : $targetDateLine.' · '.$targetDateLeftText }}</span>
                            </p>
                        @endif
                    </div>

                    @if($targetDatePassed)
                        @include('partials.classic-date-passed', ['piggyBank' => $piggyBank, 'isOwner' => $isOwner])
                    @endif

                        <!-- Add / Take Out Money Section -->
                        <div id="money-section" class="relative overflow-hidden bg-green-50 rounded-xl p-6 border border-green-200 mb-6"
                             x-data="{ mode: '{{ ($accountCheckHandoff['type'] ?? null) === 'manual_withdraw' ? 'withdraw' : 'add' }}', accountCheck: {{ empty($accountCheckHandoff) ? 'false' : 'true' }}, showConfirmEmpty: false, showEmptySummary: false, emptySummary: null, showMoneyConfirm: false, confirmation: null }"
                             @classic-money-confirm.window="confirmation = $event.detail; showMoneyConfirm = true"
                             @account-check-clear.window="accountCheck = false"
                             x-init="$watch('mode', () => window.clearAccountCheck?.())"
                             x-effect="if (emptySummary && !showEmptySummary) { window.location.reload() }">
                            {{-- Side by side when both fit; flex-wrap stacks them on phones, where the labels and the target line are too wide to share the row (#683) --}}
                            <div class="mb-4 flex flex-wrap gap-x-8 gap-y-4 sm:gap-x-12">
                                <div>
                                    <p class="text-sm font-medium text-gray-500">{{ __('Total Money Saved') }}</p>
                                    <p id="money-total" class="mt-1 text-xl font-bold text-blue-900">{{ \App\Helpers\MoneyFormatHelper::format($piggyBank->balance, $piggyBank->currency) }}</p>
                                </div>

                                {{-- What is left of the optional target, next to the total (#683). Both lines stay in the DOM so a money move can swap them without a reload. --}}
                                @if($piggyBank->hasTarget())
                                    @php
                                        $targetReachedMessage = $piggyBank->targetReachedMessage();
                                    @endphp
                                    <div id="money-target-slot">
                                        <div id="money-remaining-block" class="{{ $targetReachedMessage ? 'hidden' : '' }}">
                                            <p class="text-sm font-medium text-gray-500">{{ __('remaining_amount') }}</p>
                                            <p id="money-remaining" class="mt-1 text-xl font-bold text-blue-900">{{ \App\Helpers\MoneyFormatHelper::format($piggyBank->remaining_amount, $piggyBank->currency) }}</p>
                                        </div>
                                        <p id="money-target-reached" class="text-sm text-indigo-700 font-semibold {{ $targetReachedMessage ? '' : 'hidden' }}">{{ $targetReachedMessage }}</p>
                                        <p class="mt-1 text-sm text-gray-500">{{ __('classic_target_amount_line', ['amount' => \App\Helpers\MoneyFormatHelper::format($piggyBank->current_goal, $piggyBank->currency)]) }}</p>
                                    </div>
                                @endif
                            </div>

                            {{--
                                Progress towards the target (#584): one bar under the figures, with only the
                                percentage under it, and only with a target. It is the page's one bar; the
                                financial summary has none. classic-piggy-bank.js sets the width and the text
                                from the money-move reply. A status change reloads the page, so the colour
                                needs no JavaScript.
                            --}}
                            @if($piggyBank->hasTarget())
                                @php
                                    $moneyProgressColors = [
                                        'active' => 'bg-green-500',
                                        'paused' => 'bg-yellow-500',
                                        'done' => 'bg-blue-500',
                                        'cancelled' => 'bg-red-500',
                                    ];
                                    $moneyProgressPercent = $piggyBank->progressPercent();
                                @endphp
                                <div class="mb-4">
                                    <div class="w-full h-2.5 bg-gray-200 rounded-full overflow-hidden">
                                        <div id="money-progress-fill"
                                             class="{{ $moneyProgressColors[$piggyBank->status] ?? 'bg-indigo-500' }} h-full rounded-full"
                                             style="width: {{ $moneyProgressPercent }}%"></div>
                                    </div>
                                    <p id="money-progress-text" class="mt-1 text-sm text-indigo-700">{{ __('progress_percent_saved', ['percent' => $moneyProgressPercent]) }}</p>
                                </div>
                            @endif

                            {{--
                                Only the form is faded and locked on a done or cancelled piggy bank (#584); the
                                figures and the bar above stay at full strength. A status change reloads this
                                page, so no JavaScript toggles the classes.
                            --}}
                            <div id="money-lock" class="{{ in_array($piggyBank->status, ['done', 'cancelled']) ? 'opacity-50 pointer-events-none' : '' }}">
                            @if(! empty($accountCheckOptions))
                                @include('partials.account-check-dialog', ['options' => $accountCheckOptions, 'openId' => $piggyBank->id, 'vault' => $piggyBank->vault, 'tone' => 'card'])
                            @endif

                            <div id="money-success" class="hidden mb-4 p-3 bg-green-100 border border-green-300 rounded-lg text-green-800 text-sm font-medium transition-all duration-300"></div>
                            <div id="money-error" class="hidden mb-4 p-3 bg-red-100 border border-red-300 rounded-lg text-red-800 text-sm font-medium"></div>

                            @if($prefillOnClosedPiggyBank)
                                {{-- Reached from a savings reminder email (#680) after the piggy bank closed --}}
                                <div class="mb-4 p-3 bg-gray-100 border border-gray-300 rounded-lg text-gray-700 text-sm">{{ __('classic_money_locked_status') }}</div>
                            @endif

                            @php
                                $currencyHasDecimals = \App\Helpers\CurrencyHelper::hasDecimalPlaces($piggyBank->currency);
                            @endphp

                            @if(!in_array($piggyBank->status, ['done', 'cancelled']))
                            <div class="flex gap-2 mb-4 p-1 bg-white rounded-lg border border-gray-200 inline-flex">
                                <button type="button"
                                        @click="mode = 'add'"
                                        :class="mode === 'add' ? 'bg-green-500 text-white shadow-sm' : 'text-gray-600 hover:text-gray-800'"
                                        class="px-4 py-2 rounded-md text-sm font-medium transition-colors cursor-pointer">
                                    {{ __('classic_mode_add') }}
                                </button>
                                <button type="button"
                                        @click="mode = 'withdraw'"
                                        :class="mode === 'withdraw' ? 'bg-orange-700 text-white shadow-sm' : 'text-gray-600 hover:text-gray-800'"
                                        class="px-4 py-2 rounded-md text-sm font-medium transition-colors cursor-pointer">
                                    {{ __('classic_mode_withdraw') }}
                                </button>
                            </div>
                            @endif

                            <form id="money-form"
                                  data-url="{{ localizedRoute('localized.piggy-banks.add-remove-money', ['piggy_id' => $piggyBank->id]) }}"
                                  data-preview-url="{{ localizedRoute('localized.piggy-banks.add-remove-money.preview', ['piggy_id' => $piggyBank->id]) }}"
                                  class="space-y-4">
                                @csrf
                                <input type="hidden" name="type" id="money-type" :value="mode === 'add' ? 'manual_add' : 'manual_withdraw'" />

                                @if(!in_array($piggyBank->status, ['done', 'cancelled']))
                                    @php $quickAddChips = $piggyBank->quickAddChips(); @endphp
                                    {{--
                                        Quick-add chips (#594): the last three distinct amounts added,
                                        in add mode only. A tap fills the amount field and does not
                                        submit. classic-piggy-bank.js redraws them after each move.
                                    --}}
                                    <div id="quick-add-chips"
                                         x-show="mode === 'add'"
                                         class="flex flex-wrap gap-2 {{ empty($quickAddChips) ? 'hidden' : '' }}">
                                        @foreach($quickAddChips as $chip)
                                            <button type="button"
                                                    data-quick-amount="{{ $chip['value'] }}"
                                                    class="px-3 py-1 rounded-full border border-green-300 bg-white text-sm font-medium text-green-800 hover:bg-green-100 active:bg-green-100 cursor-pointer">
                                                + {{ $chip['label'] }}
                                            </button>
                                        @endforeach
                                    </div>
                                @endif

                                <div>
                                    <label for="money-amount" class="block text-sm font-medium text-gray-700 mb-1">
                                        <span x-text="mode === 'add' ? '{{ __('classic_amount_to_add_label') }}' : '{{ __('classic_amount_to_take_out_label') }}'"></span>
                                        <span class="text-gray-400">({{ $piggyBank->currency }})</span>
                                    </label>
                                    <input
                                        id="money-amount"
                                        name="amount"
                                        type="text"
                                        inputmode="{{ $currencyHasDecimals ? 'decimal' : 'numeric' }}"
                                        pattern="{{ $currencyHasDecimals ? '^\d{1,10}(\.\d{1,2})?$' : '^\d{1,10}$' }}"
                                        maxlength="12"
                                        required
                                        autocomplete="off"
                                        placeholder="{{ $currencyHasDecimals ? '0.00' : '0' }}"
                                        @if($prefillAmount) value="{{ $prefillAmount }}" @endif
                                        {{-- Match my bank's hand-off (#1024). classic-piggy-bank.js fills the amount from these and opens the confirmation. --}}
                                        @if(! empty($accountCheckHandoff))
                                        data-account-check-amount="{{ $accountCheckHandoff['amount'] }}"
                                        data-account-check-total="{{ $accountCheckHandoff['compared_total'] }}"
                                        @endif
                                        class="block w-full text-xl font-semibold rounded-lg border-gray-300 shadow-xs focus:border-green-500 focus:ring-green-500 py-3 px-4"
                                        {{ in_array($piggyBank->status, ['done', 'cancelled']) ? 'disabled' : '' }}
                                        oninput="window.aklumaAmount.field(this, {{ $currencyHasDecimals ? 'true' : 'false' }})"
                                    />
                                    @if($prefillAmount)
                                        <p id="money-prefill-note" class="mt-1 text-xs text-indigo-700">{{ __('classic_reminder_prefill_note') }}</p>
                                    @endif
                                    <x-currency-decimals-note :currency="$piggyBank->currency" />
                                </div>

                                <div>
                                    <label for="money-note" class="block text-xs text-gray-500 mb-1">{{ __('classic_note_label') }}</label>
                                    <input
                                        id="money-note"
                                        name="note"
                                        type="text"
                                        maxlength="255"
                                        autocomplete="off"
                                        placeholder="{{ __('classic_note_placeholder') }}"
                                        class="block w-full rounded-lg border-gray-300 shadow-xs focus:border-green-500 focus:ring-green-500 text-sm py-2 px-3"
                                        {{ in_array($piggyBank->status, ['done', 'cancelled']) ? 'disabled' : '' }}
                                    />
                                </div>

                                @if(!in_array($piggyBank->status, ['done', 'cancelled']))
                                <button
                                    type="submit"
                                    id="money-submit-btn"
                                    :class="mode === 'add' ? 'bg-green-500 hover:bg-green-600 active:bg-green-700' : 'bg-orange-700 hover:bg-orange-800 active:bg-orange-900'"
                                    class="w-full py-3 px-6 rounded-lg text-white text-lg font-bold shadow-md transition-all duration-200 cursor-pointer"
                                >
                                    <span x-text="mode === 'add' ? @js(__('classic_add_money_button')) : @js(__('classic_withdraw_button'))"></span>
                                </button>
                                @endif
                            </form>
                            </div>

                            {{-- No money moves without one question first (#847). classic-piggy-bank.js opens this with the server's formatted title, and only its button moves the money. --}}
                            <template x-if="showMoneyConfirm">
                                <x-confirmation-dialog show="showMoneyConfirm">
                                    <x-slot:title>
                                        @if(! empty($accountCheckHandoff))
                                            @include('partials.account-check-result', ['handoff' => $accountCheckHandoff, 'piggyBank' => $piggyBank, 'show' => 'accountCheck'])
                                        @endif
                                        <span class="block text-center text-lg" x-text="confirmation.title"></span>
                                    </x-slot>

                                    <x-slot:actions>
                                        <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                                            <button type="button"
                                                    @click="showMoneyConfirm = false; window.confirmClassicMoney(confirmation.type)"
                                                    x-text="confirmation.button"
                                                    :class="confirmation.type === 'manual_withdraw' ? 'bg-orange-700 hover:bg-orange-800 focus:bg-orange-800 active:bg-orange-900 focus:ring-orange-700' : 'bg-green-600 hover:bg-green-700 focus:bg-green-700 active:bg-green-800 focus:ring-green-500'"
                                                    class="w-[200px] sm:w-auto justify-center cursor-pointer inline-flex items-center px-4 py-2 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest focus:outline-none focus:ring-2 focus:ring-offset-2 transition ease-in-out duration-150">
                                            </button>

                                            <x-secondary-button
                                                @click="showMoneyConfirm = false"
                                                class="w-[200px] sm:w-auto justify-center sm:justify-start"
                                            >
                                                {{ __('Cancel') }}
                                            </x-secondary-button>
                                        </div>
                                    </x-slot:actions>
                                </x-confirmation-dialog>
                            </template>

                            {{--
                                Empty (#594): take out the whole balance and mark the piggy bank done.
                                It cannot be undone, so it sits behind a confirmation, and the summary
                                it returns is shown once before the page reloads into the done state.
                            --}}
                            @if($piggyBank->status === 'active')
                                <div class="mt-6 pt-4 border-t border-green-200">
                                    <button type="button"
                                            id="empty-piggy-bank-btn"
                                            data-url="{{ localizedRoute('localized.piggy-banks.empty', ['piggy_id' => $piggyBank->id]) }}"
                                            @click="showConfirmEmpty = true"
                                            class="w-full py-2 px-4 rounded-lg border border-orange-300 bg-white text-orange-700 font-semibold hover:bg-orange-50 active:bg-orange-100 cursor-pointer">
                                        {{ __('classic_empty_button') }}
                                    </button>
                                    <p class="mt-2 text-xs text-gray-600">{{ __('classic_empty_hint') }}</p>
                                </div>

                                <x-confirmation-dialog show="showConfirmEmpty">
                                    <x-slot:title>
                                        {{ __('classic_empty_confirm') }}
                                    </x-slot>

                                    <x-slot:actions>
                                        <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                                            <x-danger-button
                                                    @click="showConfirmEmpty = false; emptySummary = await window.emptyClassicPiggyBank(); showEmptySummary = emptySummary !== null"
                                                    class="w-[200px] sm:w-auto justify-center sm:justify-start"
                                            >
                                                {{ __('Yes, proceed') }}
                                            </x-danger-button>

                                            <x-secondary-button
                                                    @click="showConfirmEmpty = false"
                                                    class="w-[200px] sm:w-auto justify-center sm:justify-start"
                                            >
                                                {{ __('No, cancel') }}
                                            </x-secondary-button>
                                        </div>
                                    </x-slot:actions>
                                </x-confirmation-dialog>

                                <x-confirmation-dialog show="showEmptySummary">
                                    <x-slot:title>
                                        <span class="text-lg font-semibold text-gray-900">{{ __('classic_empty_summary_title') }}</span>
                                    </x-slot>

                                    <x-slot:content>
                                        <dl class="space-y-2 text-sm">
                                            <div class="flex justify-between gap-4">
                                                <dt class="text-gray-500">{{ __('classic_empty_summary_taken_out') }}</dt>
                                                <dd class="font-semibold text-gray-900" x-text="emptySummary?.taken_out"></dd>
                                            </div>
                                            <div class="flex justify-between gap-4">
                                                <dt class="text-gray-500">{{ __('classic_empty_summary_deposits') }}</dt>
                                                <dd class="font-semibold text-gray-900" x-text="emptySummary?.deposits"></dd>
                                            </div>
                                            <div class="flex justify-between gap-4">
                                                <dt class="text-gray-500">{{ __('classic_empty_summary_since') }}</dt>
                                                <dd class="font-semibold text-gray-900" x-text="emptySummary?.saving_since"></dd>
                                            </div>
                                        </dl>
                                    </x-slot>

                                    <x-slot:actions>
                                        <div class="flex justify-end">
                                            <x-primary-button type="button" @click="showEmptySummary = false">
                                                {{ __('classic_empty_summary_close') }}
                                            </x-primary-button>
                                        </div>
                                    </x-slot:actions>
                                </x-confirmation-dialog>
                            @endif
                        </div>

                    @include('partials.piggy-bank-settings', ['piggyBank' => $piggyBank])

                    @if($sharing)
                        @include('partials.piggy-bank-sharing')
                    @endif

                    <!-- Non-editable Fields -->
                    <div class="mt-8 space-y-6">
                        <!-- Image -->
                        <div class="w-32 md:w-48 mx-auto">
                            <div class="aspect-square relative overflow-hidden rounded-lg shadow-xs bg-gray-50">
                                <img src="{{ asset($piggyBank->preview_image) }}"
                                     alt="{{ $piggyBank->name }}"
                                     class="absolute inset-0 w-full h-full object-contain" />
                            </div>
                        </div>

                        <!-- Other Details -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">

                            @include('partials.classic-piggy-bank-financial-summary', ['piggyBank' => $piggyBank, 'manualTransactions' => $manualTransactions])

                            <!-- Status + More Info -->
                            <div class="space-y-4" x-data="{ showMoreInfo: false }">
                                <div x-data="{
                                    showConfirmStatus: false,
                                    statusChangeAction: '',
                                    statusChangeMessage: ''
                                }">

                                    <h3 class="text-sm font-medium text-gray-500">{{ __('Current Status') }}</h3>

                                    <div class="mt-1 space-y-2 sm:space-y-0">
                                        <div class="mb-3">
                                            <div class="flex items-center">
                                                <span class="inline-flex items-center px-3 py-1 rounded-md
                                                    {{ $piggyBank->status === 'active' ? 'bg-green-100 text-green-800' : '' }}
                                                    {{ $piggyBank->status === 'cancelled' ? 'bg-red-100 text-red-800' : '' }}
                                                    {{ $piggyBank->status === 'done' ? 'bg-blue-100 text-blue-800' : '' }}">
                                                    <div id="status-text-{{ $piggyBank->id }}" class="font-medium">
                                                        {{ ucfirst(__(strtolower($piggyBank->status))) }}
                                                    </div>
                                                </span>
                                            </div>
                                        </div>

                                        {{-- Done and Cancel stay the owner's (#576) --}}
                                        @if($piggyBank->status === 'active' && $isOwner)
                                        <div class="relative inline-block w-full sm:w-64 z-30 cursor-pointer">
                                            <label for="piggy-bank-status-{{ $piggyBank->id }}" class="text-sm text-gray-500 block mb-1 cursor-pointer">
                                                {{ __('Change Status To') }}
                                            </label>
                                            <select id="piggy-bank-status-{{ $piggyBank->id }}"
                                                    class="block w-full text-base border-gray-300 rounded-md shadow-xs focus:ring-blue-500 focus:border-blue-500 cursor-pointer"
                                                    data-piggy-bank-id="{{ $piggyBank->id }}"
                                                    data-initial-status="{{ $piggyBank->status }}">
                                                <option value="active" selected>{{ __('active') }}</option>
                                                <option value="done">{{ __('done') }}</option>
                                                <option value="cancelled">{{ __('cancelled') }}</option>
                                            </select>
                                        </div>
                                        @endif

                                        <template x-if="showConfirmStatus">
                                            <x-confirmation-dialog show="showConfirmStatus">
                                                <x-slot:title>
                                                    <span x-text="statusChangeMessage"></span>
                                                </x-slot>

                                                <x-slot:actions>
                                                    <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                                                        <x-danger-button
                                                                @click="await statusChangeAction(); showConfirmStatus = false;"
                                                                class="w-[200px] sm:w-auto justify-center sm:justify-start"
                                                        >
                                                            {{ __('Yes, proceed') }}
                                                        </x-danger-button>

                                                        <x-secondary-button
                                                                @click="showConfirmStatus = false"
                                                                class="w-[200px] sm:w-auto justify-center sm:justify-start"
                                                        >
                                                            {{ __('No, cancel') }}
                                                        </x-secondary-button>
                                                    </div>
                                                </x-slot:actions>
                                            </x-confirmation-dialog>
                                        </template>
                                    </div>
                                </div>

                                <!-- Show More/Hide Info Toggle -->
                                <div class="pt-2">
                                    <button
                                        type="button"
                                        @click="showMoreInfo = !showMoreInfo"
                                        class="w-full sm:w-auto inline-flex items-center justify-center px-4 py-2 text-sm font-medium rounded-md bg-white text-gray-700 hover:bg-gray-100 hover:text-gray-800 border border-gray-200 shadow-xs transition-colors duration-200 cursor-pointer"
                                    >
                                        <span x-text="showMoreInfo ? '{{ __('Hide Details') }}' : '{{ __('Show More') }}'"></span>
                                        <svg xmlns="http://www.w3.org/2000/svg"
                                             class="h-4 w-4 ml-2 transition-transform"
                                             :class="{ 'rotate-180': showMoreInfo }"
                                             fill="none"
                                             viewBox="0 0 24 24"
                                             stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                        </svg>
                                    </button>
                                </div>

                                <!-- Collapsible Info -->
                                <div x-show="showMoreInfo"
                                     x-transition:enter="transition ease-out duration-200"
                                     x-transition:enter-start="opacity-0 transform scale-95"
                                     x-transition:enter-end="opacity-100 transform scale-100"
                                     x-transition:leave="transition ease-in duration-150"
                                     x-transition:leave-start="opacity-100 transform scale-100"
                                     x-transition:leave-end="opacity-0 transform scale-95"
                                     class="space-y-4 pt-2 border-t border-gray-200">
                                    @env(['local', 'staging'])
                                    <div>
                                        <h3 class="text-sm font-medium text-gray-500">{{ __('piggy_bank_ID') }}</h3>
                                        <p class="mt-1 text-base text-gray-900">{{ $piggyBank->id }}</p>
                                    </div>
                                    @endenv

                                    <div>
                                        <h3 class="text-sm font-medium text-gray-500">{{ __('Link') }}</h3>
                                        @if($piggyBank->link)
                                            <a href="{{ $piggyBank->link }}" target="_blank"
                                               class="mt-1 text-base text-blue-600 hover:text-blue-800 break-all">
                                                {{ $piggyBank->link }}
                                            </a>
                                        @else
                                            <p class="mt-1 text-base text-gray-900">-</p>
                                        @endif
                                    </div>

                                    <div>
                                        <h3 class="text-sm font-medium text-gray-500">{{ __('created_at') }}</h3>
                                        <p class="mt-1 text-base text-gray-900">
                                            {{ $piggyBank->created_at?->timezone(auth()->user()->timezone ?: 'UTC')->translatedFormat('d F Y H:i') ?? '-' }}
                                        </p>
                                    </div>

                                    <div>
                                        <h3 class="text-sm font-medium text-gray-500">{{ __('updated_at') }}</h3>
                                        <p class="mt-1 text-base text-gray-900">
                                            {{ $piggyBank->updated_at?->timezone(auth()->user()->timezone ?: 'UTC')->translatedFormat('d F Y H:i') ?? '-' }}
                                        </p>
                                    </div>
                                </div>

                            </div>
                        </div>

                    </div>

                    @include('partials.piggy-bank-delete', ['piggyBank' => $piggyBank])
                </div>
            </div>
        </div>
    </div>

    <script>
        window.piggyBankTranslations = {
            confirm_done: "{{ __('Are you sure you want to mark this piggy bank as done?') }}",
            confirm_cancel: "{{ __('Are you sure you want to cancel this piggy bank?') }}",
            error: "{{ __('error') }}",
            piggy_bank_status_update_failed: "{{ __('piggy_bank_status_update_failed') }}",
        };
    </script>

    @if($prefillAmount)
        {{-- Pre-filled from a savings reminder email (#680): bring the field into view and focus it. The note goes once the saver edits or submits. --}}
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const amount = document.getElementById('money-amount');
                const note = document.getElementById('money-prefill-note');
                const hideNote = function () { if (note) note.remove(); };

                amount.scrollIntoView({ block: 'center' });
                amount.focus({ preventScroll: true });
                amount.addEventListener('input', hideNote, { once: true });
                document.getElementById('money-form').addEventListener('submit', hideNote, { once: true });
            });
        </script>
    @endif

    @vite(['resources/js/classic-piggy-bank.js'])

</x-app-layout>

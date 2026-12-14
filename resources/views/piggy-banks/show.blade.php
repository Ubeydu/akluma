
<x-app-layout>
    <x-slot name="header">
        @include('partials.replan-result')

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
                    <div class="flex flex-wrap items-center gap-2 mb-4">
                        <h1 class="font-semibold text-lg text-gray-900 leading-tight">{{ $piggyBank->name }}</h1>
                        <x-piggy-bank-type-badge :type="$piggyBank->type" />
                    </div>

                        <!-- Money card (#865): first on the page and open, outside #schedule-container, which JavaScript replaces -->
                        @php
                            $currencyHasDecimals = \App\Helpers\CurrencyHelper::hasDecimalPlaces($piggyBank->currency);
                        @endphp
                        <!-- "What is this money for?" (#847). scheduled-savings.js opens it with the preview the
                             server built, so the page does no money arithmetic; Add posts what it shows. -->
                        <section id="manual-money-section" class="mb-6 bg-green-50 rounded-xl p-6 border border-green-200"
                             aria-label="{{ __('manual_money_manual_title') }}"
                             x-data="{
                                 mode: '{{ ($accountCheckHandoff['type'] ?? null) === 'manual_withdraw' ? 'withdraw' : 'add' }}',
                                 accountCheck: {{ empty($accountCheckHandoff) ? 'false' : 'true' }},
                                 showMoneyQuestion: false,
                                 question: null,
                                 request: null,
                                 purpose: 'savings',
                                 leftover: 'toward_next',
                                 plan: 'keep',

                                 open(detail) {
                                     this.question = detail.question;
                                     this.request = detail;
                                     this.purpose = 'savings';
                                     this.leftover = 'toward_next';
                                     this.plan = 'keep';
                                     this.showMoneyQuestion = true;
                                 },

                                 async confirm() {
                                     this.showMoneyQuestion = false;
                                     const body = { ...this.request.fields, purpose: this.purpose };
                                     if (this.purpose === 'savings') {
                                         body.leftover = this.leftover;
                                         body.saving_ids = this.question.saving_ids;
                                         body.next_saving_id = this.question.next_saving_id;
                                     } else if (this.question.plan) {
                                         body.plan = this.plan;
                                     }
                                     await performAddRemoveMoney(this.request.url, body, this.request.piggyBankId);
                                 },

                                 showMoneyConfirm: false,
                                 confirmation: null,

                                 openConfirm(detail) {
                                     this.confirmation = detail.question;
                                     this.request = detail;
                                     this.plan = 'keep';
                                     this.showMoneyConfirm = true;
                                 },

                                 async confirmMove() {
                                     this.showMoneyConfirm = false;
                                     const fields = this.confirmation.plan ? { ...this.request.fields, plan: this.plan } : this.request.fields;
                                     await performAddRemoveMoney(this.request.url, fields, this.request.piggyBankId);
                                 }
                             }"
                             @money-question.window="open($event.detail)"
                             @money-confirm.window="openConfirm($event.detail)"
                             @money-mode-add.window="mode = 'add'"
                             @account-check-clear.window="accountCheck = false"
                             x-init="$watch('mode', () => window.clearAccountCheck?.())">
                            {{-- Same layout as the classic card (show-classic.blade.php, #683): side by side when both fit, stacked on phones (#897) --}}
                            <div class="mb-4 flex flex-wrap gap-x-8 gap-y-4 sm:gap-x-12">
                                <div>
                                    <p class="text-sm font-medium text-gray-500">{{ __('Total Money You Saved') }}</p>
                                    <p id="money-card-total" class="mt-1 text-xl font-bold text-blue-900">{{ \App\Helpers\MoneyFormatHelper::format($piggyBank->balance, $piggyBank->currency) }}</p>
                                </div>
                                <div>
                                    <p class="text-sm font-medium text-gray-500">{{ __('remaining_amount') }}</p>
                                    {{-- Same figure and note as the financial summary's Remaining amount, negative once the goal is passed (#897) --}}
                                    <p class="mt-1 text-xl font-bold text-blue-900">
                                        <span id="money-card-remaining">{{ \App\Helpers\MoneyFormatHelper::format($piggyBank->remaining_amount, $piggyBank->currency) }}</span>
                                        <span id="money-card-extra-savings" class="ml-2 align-middle text-xs font-normal text-green-700 bg-green-50 px-2 py-1 rounded {{ $piggyBank->remaining_amount < 0 ? 'inline-block' : 'hidden' }}">{{ __('extra_savings_note') }}</span>
                                    </p>
                                    <p class="mt-1 text-sm text-gray-500">{{ __('money_card_goal_label') }} <span id="money-card-goal" class="text-gray-700">{{ \App\Helpers\MoneyFormatHelper::format($piggyBank->current_goal, $piggyBank->currency) }}</span></p>
                                </div>
                            </div>

                            {{--
                                Progress towards the goal (#584): one bar under the two figures, with only the
                                percentage under it. syncMoneyCard() in scheduled-savings.js rewrites the width,
                                the colour and the text from the schedule partial after every change, and the
                                partial holds the same colour map, because a pause or a resume changes the
                                colour without a reload.
                            --}}
                            @php
                                $moneyCardProgressColors = [
                                    'active' => 'bg-green-500',
                                    'paused' => 'bg-yellow-500',
                                    'done' => 'bg-blue-500',
                                    'cancelled' => 'bg-red-500',
                                ];
                                $moneyCardProgressPercent = $piggyBank->progressPercent();
                            @endphp
                            <div class="mb-4">
                                <div class="w-full h-2.5 bg-gray-200 rounded-full overflow-hidden">
                                    <div id="money-card-progress-fill"
                                         class="{{ $moneyCardProgressColors[$piggyBank->status] ?? 'bg-indigo-500' }} h-full rounded-full"
                                         style="width: {{ $moneyCardProgressPercent }}%"></div>
                                </div>
                                <p id="money-card-progress-text" class="mt-1 text-sm text-indigo-700">{{ __('progress_percent_saved', ['percent' => $moneyCardProgressPercent]) }}</p>
                            </div>

                            {{--
                                Only the form is faded and locked on a done, paused or cancelled piggy bank (#584);
                                the figures and the bar above stay at full strength. setManualMoneySectionDisabled()
                                in scheduled-savings.js toggles the same two classes on this wrapper, because the
                                status changes without a reload.
                            --}}
                            <div id="manual-money-lock" class="{{ in_array($piggyBank->status, ['done', 'paused', 'cancelled']) ? 'opacity-50 pointer-events-none' : '' }}">
                            @if(! empty($accountCheckOptions))
                                @include('partials.account-check-dialog', ['options' => $accountCheckOptions, 'openId' => $piggyBank->id, 'vault' => $piggyBank->vault, 'tone' => 'card'])
                            @endif

                                <form id="manual-money-form"
                                      method="POST"
                                      action="{{ localizedRoute('localized.piggy-banks.add-remove-money', ['piggy_id' => $piggyBank->id]) }}"
                                      data-preview-url="{{ localizedRoute('localized.piggy-banks.add-remove-money.preview', ['piggy_id' => $piggyBank->id]) }}"
                                      class="space-y-4">
                                    @csrf

                                    {{-- Inside the form, so setManualMoneySectionDisabled() disables the switch with the fields --}}
                                    <div class="grid grid-cols-2 gap-1 p-1 bg-white rounded-lg border border-gray-200">
                                        <button type="button"
                                                @click="mode = 'add'"
                                                :class="mode === 'add' ? 'bg-green-500 text-white shadow-sm' : 'text-gray-600 hover:text-gray-800'"
                                                :aria-pressed="mode === 'add'"
                                                {{ in_array($piggyBank->status, ['done', 'paused', 'cancelled']) ? 'disabled' : '' }}
                                                class="px-4 py-2 rounded-md text-sm font-medium transition-colors cursor-pointer">
                                            {{ __('classic_mode_add') }}
                                        </button>
                                        <button type="button"
                                                @click="mode = 'withdraw'"
                                                :class="mode === 'withdraw' ? 'bg-orange-700 text-white shadow-sm' : 'text-gray-600 hover:text-gray-800'"
                                                :aria-pressed="mode === 'withdraw'"
                                                {{ in_array($piggyBank->status, ['done', 'paused', 'cancelled']) ? 'disabled' : '' }}
                                                class="px-4 py-2 rounded-md text-sm font-medium transition-colors cursor-pointer">
                                            {{ __('classic_mode_withdraw') }}
                                        </button>
                                    </div>

                                    {{--
                                        The next saving's amount (#865), in add mode only, while a saving is pending.
                                        A tap fills the amount field and does not submit. syncMoneyCard() in
                                        scheduled-savings.js rewrites it from the schedule partial after every change.
                                    --}}
                                    @php $nextSavingChip = $piggyBank->nextSavingChip(); @endphp
                                    <div id="money-card-chips"
                                         x-show="mode === 'add'"
                                         class="flex flex-wrap gap-2 {{ $nextSavingChip ? '' : 'hidden' }}">
                                        <button type="button"
                                                id="money-card-next-chip"
                                                data-next-saving-amount="{{ $nextSavingChip['value'] ?? '' }}"
                                                {{ in_array($piggyBank->status, ['done', 'paused', 'cancelled']) ? 'disabled' : '' }}
                                                class="px-3 py-1 rounded-full border border-green-300 bg-white text-sm font-medium text-green-800 hover:bg-green-100 active:bg-green-100 cursor-pointer">{{ $nextSavingChip['label'] ?? '' }}</button>
                                    </div>

                                    <div>
                                        <label for="manual-amount" class="block text-sm font-medium text-gray-700 mb-1">
                                            <span x-text="mode === 'add' ? @js(__('classic_amount_to_add_label')) : @js(__('classic_amount_to_take_out_label'))">{{ __('classic_amount_to_add_label') }}</span>
                                            <span class="text-gray-400">({{ $piggyBank->currency }})</span>
                                        </label>
                                        <input
                                            id="manual-amount"
                                            name="amount"
                                            type="text"
                                            inputmode="{{ $currencyHasDecimals ? 'decimal' : 'numeric' }}"
                                            pattern="{{ $currencyHasDecimals ? '^\d{1,10}(\.\d{1,2})?$' : '^\d{1,10}$' }}"
                                            maxlength="12"
                                            placeholder="{{ $currencyHasDecimals ? '0.00' : '0' }}"
                                            class="block w-full text-xl font-semibold rounded-lg border-gray-300 shadow-xs focus:border-green-500 focus:ring-green-500 py-3 px-4"
                                            required
                                            autocomplete="off"
                                            {{ in_array($piggyBank->status, ['done', 'paused', 'cancelled']) ? 'disabled' : '' }}
                                            {{-- Match my bank's hand-off (#1024). scheduled-savings.js fills the amount from these and opens the dialog. --}}
                                            @if(! empty($accountCheckHandoff))
                                            data-account-check-amount="{{ $accountCheckHandoff['amount'] }}"
                                            data-account-check-total="{{ $accountCheckHandoff['compared_total'] }}"
                                            @endif
                                            oninput="window.aklumaAmount.field(this, {{ $currencyHasDecimals ? 'true' : 'false' }})"
                                        />
                                        <x-currency-decimals-note :currency="$piggyBank->currency" />
                                        <p id="manual-amount-hint" class="mt-2 hidden text-sm text-blue-800" aria-live="polite"></p>
                                        <x-input-error :messages="$errors->get('amount')" class="mt-2" />
                                    </div>

                                    <div>
                                        <label for="manual-note" class="block text-xs text-gray-500 mb-1">{{ __('classic_note_label') }}</label>
                                        <input
                                            id="manual-note"
                                            name="note"
                                            type="text"
                                            maxlength="255"
                                            autocomplete="off"
                                            placeholder="{{ __('classic_note_placeholder') }}"
                                            class="block w-full rounded-lg border-gray-300 shadow-xs focus:border-green-500 focus:ring-green-500 text-sm py-2 px-3"
                                            {{ in_array($piggyBank->status, ['done', 'paused', 'cancelled']) ? 'disabled' : '' }}
                                        />
                                        <x-input-error :messages="$errors->get('note')" class="mt-2" />
                                    </div>

                                    <input type="hidden" name="type" id="manual-type" value="manual_add" :value="mode === 'add' ? 'manual_add' : 'manual_withdraw'" />

                                    <button
                                        type="submit"
                                        {{ in_array($piggyBank->status, ['done', 'paused', 'cancelled']) ? 'disabled' : '' }}
                                        :class="mode === 'add' ? 'bg-green-500 hover:bg-green-600 active:bg-green-700' : 'bg-orange-700 hover:bg-orange-800 active:bg-orange-900'"
                                        class="w-full py-3 px-6 rounded-lg text-white text-lg font-bold shadow-md transition-all duration-200 cursor-pointer">
                                        <span x-text="mode === 'add' ? @js(__('manual_add_money_button')) : @js(__('manual_withdraw_money_button'))">{{ __('manual_add_money_button') }}</span>
                                    </button>

                                    <p class="text-sm text-gray-700">{{ __('money_card_any_amount_note') }}</p>
                                </form>
                            </div>

                            <template x-if="showMoneyQuestion">
                                <x-confirmation-dialog show="showMoneyQuestion">
                                    <x-slot:title>
                                        @if(! empty($accountCheckHandoff))
                                            @include('partials.account-check-result', ['handoff' => $accountCheckHandoff, 'piggyBank' => $piggyBank, 'show' => 'accountCheck'])
                                        @endif
                                        <span class="block text-center text-lg">{{ __('add_money_question_title') }}</span>
                                    </x-slot>

                                    <x-slot:content>
                                        {{-- The radios here show their focus ring for keyboard focus only (#1105). The choices
                                             are nested, and a ring left by a click made one picked radio look more selected
                                             than the other. --}}
                                        <div class="flex flex-col gap-3 text-left">
                                            {{-- Less than the next saving: put it toward that saving, or keep it as extra money --}}
                                            <template x-if="question.rows.length === 0">
                                                <div class="flex flex-col gap-4">
                                                    <label class="flex items-start gap-3 cursor-pointer">
                                                        <input type="radio" name="money_choice" :checked="purpose === 'savings'" @change="purpose = 'savings'; leftover = 'toward_next'" class="mt-1 h-5 w-5 text-blue-600 border-gray-300 focus:ring-0 focus:ring-offset-0 focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-blue-500">
                                                        <span class="flex flex-col">
                                                            <span class="font-semibold text-gray-900" x-text="question.leftover.toward_label"></span>
                                                            <span class="text-sm text-gray-600" x-text="question.leftover.toward_text"></span>
                                                        </span>
                                                    </label>
                                                    <label class="flex items-start gap-3 cursor-pointer">
                                                        <input type="radio" name="money_choice" :checked="purpose === 'extra'" @change="purpose = 'extra'" class="mt-1 h-5 w-5 text-blue-600 border-gray-300 focus:ring-0 focus:ring-offset-0 focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-blue-500">
                                                        <span class="font-semibold text-gray-900">{{ __('add_money_option_extra') }}</span>
                                                    </label>
                                                    {{-- Extra money that would end the plan above the goal (#1105): keep the plan or lower the savings --}}
                                                    <template x-if="question.plan">
                                                        <div x-show="purpose === 'extra'" class="money-plan-block ml-8 border-t border-gray-200 pt-3">
                                                            <x-money-plan-choices plan="question.plan" />
                                                        </div>
                                                    </template>
                                                </div>
                                            </template>

                                            {{-- Covers at least one saving: the list, then what happens to any money left over --}}
                                            <template x-if="question.rows.length > 0">
                                                <div class="flex flex-col gap-3">
                                                    <div @click="purpose = 'savings'"
                                                         :class="purpose === 'savings' ? 'border-blue-600' : 'border-gray-200'"
                                                         class="rounded-xl border-2 p-4 cursor-pointer">
                                                        <label class="flex items-center gap-3 cursor-pointer">
                                                            <input type="radio" name="money_purpose" value="savings" x-model="purpose" class="h-5 w-5 text-blue-600 border-gray-300 focus:ring-0 focus:ring-offset-0 focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-blue-500">
                                                            <span class="font-semibold text-gray-900">{{ __('add_money_option_savings') }}</span>
                                                        </label>

                                                        <div x-show="purpose === 'savings'" class="mt-4 flex flex-col gap-3 border-t border-gray-200 pt-4">
                                                            <div class="rounded-lg bg-gray-50 px-4 py-1 text-sm divide-y divide-gray-200">
                                                                <template x-for="row in question.rows">
                                                                    <div class="flex items-center justify-between gap-3 py-2">
                                                                        <span class="flex items-start gap-2">
                                                                            <svg class="mt-0.5 h-4 w-4 shrink-0 text-green-600" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path></svg>
                                                                            <span class="flex flex-col">
                                                                                <span class="text-gray-900" x-text="row.date"></span>
                                                                                <span x-show="row.overdue" class="text-xs text-red-700">{{ __('add_money_overdue') }}</span>
                                                                            </span>
                                                                        </span>
                                                                        <span class="text-right font-semibold text-gray-900" x-text="row.amount"></span>
                                                                    </div>
                                                                </template>
                                                            </div>

                                                            <template x-if="question.leftover">
                                                                <div class="flex flex-col gap-3">
                                                                    <p class="font-semibold text-gray-900" x-text="question.leftover.heading"></p>
                                                                    <label class="flex items-start gap-3 cursor-pointer">
                                                                        <input type="radio" name="money_leftover" value="toward_next" x-model="leftover" class="mt-1 h-5 w-5 text-blue-600 border-gray-300 focus:ring-0 focus:ring-offset-0 focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-blue-500">
                                                                        <span class="flex flex-col">
                                                                            <span class="text-gray-900" x-text="question.leftover.toward_label"></span>
                                                                            <span class="text-sm text-gray-600" x-text="question.leftover.toward_text"></span>
                                                                        </span>
                                                                    </label>
                                                                    <label class="flex items-center gap-3 cursor-pointer">
                                                                        <input type="radio" name="money_leftover" value="extra" x-model="leftover" class="h-5 w-5 text-blue-600 border-gray-300 focus:ring-0 focus:ring-offset-0 focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-blue-500">
                                                                        <span class="text-gray-900">{{ __('add_money_keep_extra') }}</span>
                                                                    </label>
                                                                </div>
                                                            </template>

                                                            <p x-show="question.all_covered" class="text-sm font-semibold text-gray-900" x-text="question.all_covered"></p>

                                                            <p x-show="question.completes_goal" class="flex items-center gap-2 rounded-lg bg-green-50 px-4 py-3 text-sm text-green-800">
                                                                <svg class="h-4 w-4 shrink-0 text-green-600" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path></svg>
                                                                {{ __('add_money_completes_goal') }}
                                                            </p>
                                                        </div>
                                                    </div>

                                                    <div @click="purpose = 'extra'"
                                                         :class="purpose === 'extra' ? 'border-blue-600' : 'border-gray-200'"
                                                         class="rounded-xl border-2 p-4 cursor-pointer">
                                                        <label class="flex items-center gap-3 cursor-pointer">
                                                            <input type="radio" name="money_purpose" value="extra" x-model="purpose" class="h-5 w-5 text-blue-600 border-gray-300 focus:ring-0 focus:ring-offset-0 focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-blue-500">
                                                            <span class="font-semibold text-gray-900">{{ __('add_money_option_extra') }}</span>
                                                        </label>

                                                        {{-- Extra money that would end the plan above the goal (#1105): keep the plan or lower the savings --}}
                                                        <template x-if="question.plan">
                                                            <div x-show="purpose === 'extra'" class="money-plan-block mt-3 border-t border-gray-200 pt-3">
                                                                <x-money-plan-choices plan="question.plan" />
                                                            </div>
                                                        </template>
                                                    </div>
                                                </div>
                                            </template>
                                        </div>
                                    </x-slot:content>

                                    <x-slot:actions>
                                        <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                                            <button type="button"
                                                    @click="confirm()"
                                                    x-text="question.button"
                                                    class="w-[200px] sm:w-auto justify-center cursor-pointer inline-flex items-center px-4 py-2 bg-green-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-green-700 focus:bg-green-700 active:bg-green-800 focus:outline-none focus:ring-2 focus:ring-green-500 focus:ring-offset-2 transition ease-in-out duration-150">
                                            </button>

                                            <x-secondary-button
                                                @click="showMoneyQuestion = false"
                                                class="w-[200px] sm:w-auto justify-center sm:justify-start"
                                            >
                                                {{ __('Cancel') }}
                                            </x-secondary-button>
                                        </div>
                                    </x-slot:actions>
                                </x-confirmation-dialog>
                            </template>

                            <!-- The short confirmation (#847): every other money move asks once before it happens -->
                            <template x-if="showMoneyConfirm">
                                <x-confirmation-dialog show="showMoneyConfirm">
                                    <x-slot:title>
                                        @if(! empty($accountCheckHandoff))
                                            @include('partials.account-check-result', ['handoff' => $accountCheckHandoff, 'piggyBank' => $piggyBank, 'show' => 'accountCheck'])
                                        @endif
                                        <span class="block text-center text-lg" x-text="confirmation.title"></span>
                                    </x-slot>

                                    <x-slot:actions>
                                        {{-- A take out that would leave the plan short (#1105): keep the plan or raise the next
                                             savings. Here and not in a content slot, which would add its top margin to every
                                             short confirmation; hidden, this block takes no space. --}}
                                        <div x-show="confirmation.plan" class="money-plan-block -mt-2 mb-4">
                                            <x-money-plan-choices plan="confirmation.plan" keep-class="text-orange-700" cards />
                                        </div>

                                        <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                                            <button type="button"
                                                    @click="confirmMove()"
                                                    x-text="confirmation.button"
                                                    :class="request.fields.type === 'manual_withdraw' ? 'bg-orange-700 hover:bg-orange-800 focus:bg-orange-800 active:bg-orange-900 focus:ring-orange-700' : 'bg-green-600 hover:bg-green-700 focus:bg-green-700 active:bg-green-800 focus:ring-green-500'"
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
                        </section>

                        <!-- Savings Schedule; the wrapper keeps the gap above the settings card through every swap of #schedule-container -->
                        <div class="mb-6">
                            @include('partials.schedule')
                        </div>

                    @include('partials.piggy-bank-settings', ['piggyBank' => $piggyBank])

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

                            @include('partials.piggy-bank-financial-summary', ['piggyBank' => $piggyBank])

                            <!-- Additional Information -->
                            <div class="space-y-4" x-data="{ showMoreInfo: false }">
                                <!-- Always Visible: Current Status -->
                                <div x-data="{
                                    showConfirmCancel: false,
                                    statusChangeAction: '',
                                    statusChangeMessage: ''
                                }">

                                    <h3 class="text-sm font-medium text-gray-500">{{ __('Current Status') }}</h3>

                                    <div class="mt-1 space-y-2 sm:space-y-0">

                                        {{-- Current Status Display --}}
                                        <div class="mb-3">
                                            <div class="flex items-center">
                                                <span class="inline-flex items-center px-3 py-1 rounded-md
                                                    {{ $piggyBank->status === 'active' ? 'bg-green-100 text-green-800' : '' }}
                                                    {{ $piggyBank->status === 'paused' ? 'bg-yellow-100 text-yellow-800' : '' }}
                                                    {{ $piggyBank->status === 'cancelled' ? 'bg-red-100 text-red-800' : '' }}
                                                    {{ $piggyBank->status === 'done' ? 'bg-blue-100 text-blue-800' : '' }}">
                                                    <div id="status-text-{{ $piggyBank->id }}" class="font-medium">
                                                        {{ ucfirst(__(strtolower($piggyBank->status))) }}
                                                    </div>
                                                </span>
                                            </div>
                                        </div>

                                        {{-- Status Change Actions --}}
                                        <div class="relative inline-block w-full sm:w-64 z-30">
                                            <label for="piggy-bank-status-{{ $piggyBank->id }}" class="text-sm text-gray-500 block mb-1">
                                                {{ __('Change Status To') }}
                                            </label>
                                            <select id="piggy-bank-status-{{ $piggyBank->id }}"
                                                    class="block w-full text-base border-gray-300 rounded-md shadow-xs focus:ring-blue-500 focus:border-blue-500 cursor-pointer disabled:cursor-not-allowed {{ in_array($piggyBank->status, ['done', 'cancelled']) ? 'opacity-50 cursor-not-allowed' : '' }}"
                                                    data-initial-status="{{ $piggyBank->status }}"
                                                    {{ in_array($piggyBank->status, ['done', 'cancelled']) ? 'disabled' : '' }}>
                                                @foreach(\App\Models\PiggyBank::getStatusOptions() as $statusOption)
                                                    <option value="{{ $statusOption }}" {{ $piggyBank->status === $statusOption ? 'selected' : '' }}>
                                                        {{ __(strtolower($statusOption)) }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>

                                        <template x-if="showConfirmCancel">
                                            <x-confirmation-dialog>
                                                <x-slot:title>
                                                    <span x-text="statusChangeMessage"></span>
                                                </x-slot>

                                                <x-slot:actions>
                                                    <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                                                        <x-danger-button
                                                                @click="await statusChangeAction(); showConfirmCancel = false;"
                                                                class="w-[200px] sm:w-auto justify-center sm:justify-start"
                                                        >
                                                            {{ __('Yes, proceed') }}
                                                        </x-danger-button>

                                                        <x-secondary-button
                                                                @click="showConfirmCancel = false; console.log('No clicked')"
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

                                <!-- Show More/Hide Details Toggle Button -->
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

                                <!-- Collapsible Details Section -->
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
                                        <h3 class="text-sm font-medium text-gray-500">{{ __('Saving Frequency') }}</h3>
                                        <p class="mt-1 text-base text-gray-900">{{ __(strtolower($piggyBank->selected_frequency)) }}</p>
                                    </div>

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

                        @if(app()->environment('local'))
                            <div class="bg-yellow-50 p-4 rounded-lg mb-4 border border-yellow-200">
                                <h3 class="font-semibold text-yellow-800 mb-2">Test Tools</h3>
                                <div class="flex items-center gap-4">
                                    <form action="{{ localizedRoute('localized.test.set-date', ['piggy_id' => $piggyBank->id]) }}" method="POST" class="flex items-center gap-2">
                                        @csrf
                                        <input
                                                type="date"
                                                name="test_date"
                                                class="rounded-md border-gray-300"
                                                value="{{ session('test_date') ?? now()->format('Y-m-d') }}"
                                        >
                                        <button type="submit" class="px-3 py-1 bg-yellow-500 text-white rounded-md hover:bg-yellow-600">
                                            Set Test Date
                                        </button>
                                    </form>
                                    @if(session('test_date'))
                                        <form action="{{ localizedRoute('localized.test.clear-date', ['piggy_id' => $piggyBank->id]) }}" method="POST">
                                            @csrf
                                            <button type="submit" class="px-3 py-1 bg-gray-500 text-white rounded-md hover:bg-gray-600">
                                                Clear Test Date
                                            </button>
                                        </form>
                                    @endif
                                    <div class="text-sm text-gray-600">
                                        Current test date:
                                        <span class="font-medium">
                                            {{ session('test_date') ? Carbon\Carbon::parse(session('test_date'))->format('Y-m-d') : 'Not set' }}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        @endif

                        <!-- Savings Guide (Collapsible) -->
                        <div class="bg-blue-50 p-4 rounded-lg border-l-4 border-blue-400">
                            <!-- Title + Icon + Show Guide Button, responsive row -->
                            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                                <div class="flex items-center">
                                    <div class="shrink-0 mt-1">
                                        <svg class="h-6 w-6 min-w-[1.5rem] text-blue-400 mr-2" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                            <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd" />
                                        </svg>
                                    </div>
                                    <h3 class="text-lg font-medium text-blue-800">
                                        {{ __('How to mark your savings as complete') }}
                                    </h3>
                                </div>
                                <button type="button" id="savingsGuideToggle"
                                        class="w-full sm:w-auto inline-flex items-center justify-center px-4 py-2 text-sm font-medium rounded-md bg-white text-gray-700 hover:bg-gray-100 hover:text-gray-800 border border-gray-200 shadow-xs transition-colors duration-200 cursor-pointer mt-3 sm:mt-0">
                                    <span id="savingsToggleText">{{ __('Show Guide') }}</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 ml-2 transition-transform" id="savingsToggleIcon" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                    </svg>
                                </button>
                            </div>

                            <!-- All remaining content flows below, full width -->
                            <div class="mt-3">
                                <div id="savingsGuideContainer" class="hidden">
                                    <!-- Mobile-friendly mini table with arrow space -->
                                    <div class="bg-white rounded-lg border border-gray-200 overflow-hidden mb-3 opacity-75">
                                        <div class="bg-gray-50 px-6 sm:px-8 py-2 border-b border-gray-200">
                                            <div class="grid grid-cols-3 sm:grid-cols-5 gap-2 sm:gap-4 text-xs font-medium text-gray-500 uppercase tracking-wide">
                                                <div class="text-center text-[10px] sm:text-xs">{{ __('Saved') }}</div>
                                                <div class="text-[10px] sm:text-xs">#</div>
                                                <div class="text-[10px] sm:text-xs hidden sm:block">{{ __('Date') }}</div>
                                                <div class="text-[10px] sm:text-xs">{{ __('Amount') }}</div>
                                                <div class="text-[10px] sm:text-xs hidden sm:block">{{ __('Status') }}</div>
                                            </div>
                                        </div>
                                        <div class="divide-y divide-gray-200">
                                            <!-- Completed Row -->
                                            <div class="px-6 sm:px-8 py-3">
                                                <div class="grid grid-cols-3 sm:grid-cols-5 gap-2 sm:gap-4 items-center text-xs sm:text-sm">
                                                    <div class="flex justify-center">
                                                        <div class="w-4 h-4 bg-blue-500 border-2 border-blue-500 rounded flex items-center justify-center">
                                                            <svg class="w-2 h-2 sm:w-3 sm:h-3 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"></path>
                                                            </svg>
                                                        </div>
                                                    </div>
                                                    <div class="text-gray-900">1</div>
                                                    <div class="text-gray-900 hidden sm:block">09 Jul</div>
                                                    <div class="text-gray-900 text-xs sm:text-sm">€70</div>
                                                    <div class="text-green-600 font-medium text-xs hidden sm:block">{{ __('saved') }}</div>
                                                </div>
                                            </div>

                                            <!-- Pending Row with Arrow -->
                                            <div class="px-6 sm:px-8 py-4 relative">
                                                <!-- Large visible arrow pointing to checkbox -->
                                                <div class="absolute left-16 sm:left-32 top-1/2 transform -translate-y-1/2 flex items-center">
                                                    <div class="bg-blue-600 text-white px-2 py-1 rounded-full text-xs font-bold animate-pulse shadow-lg">
                                                        ← {{ __('Click') }}
                                                    </div>
                                                </div>

                                                <div class="grid grid-cols-3 sm:grid-cols-5 gap-2 sm:gap-4 items-center text-xs sm:text-sm">
                                                    <div class="flex justify-center">
                                                        <div class="w-4 h-4 border-2 border-gray-300 rounded bg-white"></div>
                                                    </div>
                                                    <div class="text-gray-900">2</div>
                                                    <div class="text-gray-900 hidden sm:block">16 Jul</div>
                                                    <div class="text-gray-900 text-xs sm:text-sm">€70</div>
                                                    <div class="text-yellow-600 font-medium text-xs hidden sm:block">{{ __('pending') }}</div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Instruction Text -->
                                    <p class="text-sm sm:text-base text-black-700">
                                        ✓ {{ __('Each time you save money according to your schedule, tick the checkbox to mark it as saved and track your progress.') }}
                                    </p>
                                </div>
                            </div>
                        </div>

                        {{-- Change Your Plan (#573), which replaced the Recalculate Saving Schedule section --}}
                        @include('partials.replan-form', ['piggyBank' => $piggyBank])

                        <!-- Reminder Day Section -->
                        @if(in_array($piggyBank->selected_frequency, ['weeks', 'two_weeks', 'months']))
                            @php
                                $firstPendingSavingDate = $piggyBank->scheduledSavings()
                                    ->where('status', 'pending')
                                    ->active()
                                    ->orderBy('saving_number')
                                    ->value('saving_date');

                                // Weekly and every-two-weeks plans choose an ISO weekday, monthly plans a day of the month (#577, #1092).
                                $reminderDayIsWeekday = in_array($piggyBank->selected_frequency, ['weeks', 'two_weeks'], true);
                                $reminderDayField = $reminderDayIsWeekday ? 'reminder_weekday' : 'reminder_day_of_month';
                                $reminderDayOptions = $reminderDayIsWeekday
                                    ? app(\App\Services\SavingDayService::class)->weekdayNames()
                                    : array_combine(range(1, 31), range(1, 31));

                                $firstPendingSavingDay = null;
                                if ($firstPendingSavingDate) {
                                    $firstPendingSaving = \Carbon\Carbon::parse($firstPendingSavingDate);
                                    $firstPendingSavingDay = $reminderDayIsWeekday ? $firstPendingSaving->isoWeekday() : $firstPendingSaving->day;
                                }

                                $currentReminderDay = (int) old(
                                    $reminderDayField,
                                    $piggyBank->{$reminderDayField} ?? $firstPendingSavingDay ?? 1
                                );

                                $reminderDayDisabled = in_array($piggyBank->status, ['done', 'cancelled', 'paused']);
                            @endphp

                            <div id="reminder-day-section" class="mb-6 bg-indigo-50 p-4 rounded-lg border-l-4 border-indigo-400 {{ $reminderDayDisabled ? 'opacity-50' : '' }}" x-data="{ showConfirmReminderDay: false }">
                                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-3">
                                    <div class="flex items-center">
                                        <svg class="h-6 w-6 min-w-[1.5rem] text-indigo-400 mr-2" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                            <path fill-rule="evenodd" d="M6 2a1 1 0 00-1 1v1H4a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V6a2 2 0 00-2-2h-1V3a1 1 0 10-2 0v1H7V3a1 1 0 00-1-1zm0 5a1 1 0 000 2h8a1 1 0 100-2H6z" clip-rule="evenodd" />
                                        </svg>
                                        <h3 class="text-lg font-medium text-indigo-800 leading-snug">
                                            {{ __('Choose Your Reminder Day') }}
                                        </h3>
                                    </div>
                                    <button
                                        type="button"
                                        id="toggle-reminder-day"
                                        class="w-full sm:w-auto mt-3 sm:mt-0 inline-flex items-center justify-center px-4 py-2 text-sm font-medium rounded-md bg-white text-gray-700 border border-gray-200 shadow-xs transition-colors duration-200 {{ $reminderDayDisabled ? 'cursor-not-allowed' : 'cursor-pointer hover:bg-gray-100 hover:text-gray-800' }}"
                                        {{ $reminderDayDisabled ? 'disabled' : '' }}
                                        onclick="const c=document.getElementById('reminder-day-collapsible'); const t=document.getElementById('toggle-reminder-day-text'); c.classList.toggle('hidden'); t.innerText = c.classList.contains('hidden') ? '{{ __('Show Form') }}' : '{{ __('Hide Form') }}';"
                                    >
                                        <span id="toggle-reminder-day-text">{{ $errors->has($reminderDayField) ? __('Hide Form') : __('Show Form') }}</span>
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 ml-2 transition-transform" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                        </svg>
                                    </button>
                                </div>

                                <div id="reminder-day-collapsible" class="{{ $errors->has($reminderDayField) ? '' : 'hidden' }} mt-4">
                                    <p class="text-sm text-indigo-800 mb-2">
                                        @if($reminderDayIsWeekday)
                                            {{ __('Pick the day of the week your saving reminders should arrive, for example the day after you get paid.') }}
                                        @else
                                            {{ __('Pick the day of the month your saving reminders should arrive, for example the day after you get paid.') }}
                                        @endif
                                        {{ __('Your pending savings move to that day. The amounts, the number of savings and your goal all stay the same.') }}
                                        <strong>{{ __('Your completed savings will remain unchanged.') }}</strong>
                                    </p>
                                    <p class="text-sm text-indigo-800 mb-4">
                                        @if($reminderDayIsWeekday)
                                            {{ __('Each saving stays in its own week, from Monday to Sunday.') }}
                                            @if($piggyBank->selected_frequency === 'two_weeks')
                                                {{ __('If the day you choose has already passed this week, your next saving keeps its current date and the new day starts from the saving after it.') }}
                                            @else
                                                {{ __('If the day you choose has already passed this week, your next saving keeps its current date and the new day starts from next week.') }}
                                            @endif
                                        @else
                                            {{ __('If a month is too short for your day, its last day is used.') }}
                                            {{ __('Pick 31 for the last day of every month.') }}
                                            {{ __('If the day you choose has already passed this month, your next saving keeps its current date and the new day starts from next month.') }}
                                        @endif
                                        {{ __('Savings whose date has already passed are left as they are.') }}
                                    </p>

                                    <form method="POST"
                                          id="reminder-day-form"
                                          action="{{ localizedRoute('localized.piggy-banks.reminder-day', ['piggy_id' => $piggyBank->id]) }}"
                                          class="flex flex-col md:flex-row md:items-start gap-4"
                                          x-ref="reminderDayForm">
                                        @csrf

                                        <div class="flex-1">
                                            <x-input-label :for="$reminderDayField" :value="$reminderDayIsWeekday ? __('Reminder Day of the Week') : __('Reminder Day of the Month')" />
                                            <select id="{{ $reminderDayField }}"
                                                    name="{{ $reminderDayField }}"
                                                    class="mt-1 block w-full text-base border-gray-300 rounded-md shadow-xs focus:ring-blue-500 focus:border-blue-500 cursor-pointer disabled:cursor-not-allowed {{ $reminderDayDisabled ? 'cursor-not-allowed' : '' }}"
                                                    {{ $reminderDayDisabled ? 'disabled' : '' }}>
                                                @foreach($reminderDayOptions as $day => $dayLabel)
                                                    <option value="{{ $day }}" {{ $currentReminderDay === $day ? 'selected' : '' }}>
                                                        {{ ! $reminderDayIsWeekday && $day === 31 ? __('day_31_option') : $dayLabel }}
                                                    </option>
                                                @endforeach
                                            </select>
                                            <x-input-error :messages="$errors->get($reminderDayField)" class="mt-2" />
                                        </div>

                                        <div class="md:mt-6">
                                            <button
                                                type="button"
                                                @click.prevent="showConfirmReminderDay = true"
                                                class="w-full md:w-auto inline-flex items-center justify-center px-6 py-2.5 text-white font-medium rounded-md shadow-xs transition-colors duration-200 {{ $reminderDayDisabled ? 'bg-indigo-300 cursor-not-allowed' : 'bg-indigo-500 hover:bg-indigo-600 cursor-pointer' }}"
                                                {{ $reminderDayDisabled ? 'disabled' : '' }}
                                            >
                                                <svg class="h-5 w-5 mr-2" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                                    <path fill-rule="evenodd" d="M6 2a1 1 0 00-1 1v1H4a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V6a2 2 0 00-2-2h-1V3a1 1 0 10-2 0v1H7V3a1 1 0 00-1-1zm0 5a1 1 0 000 2h8a1 1 0 100-2H6z" clip-rule="evenodd" />
                                                </svg>
                                                {{ __('Update Reminder Day') }}
                                            </button>
                                        </div>
                                    </form>

                                    <template x-if="showConfirmReminderDay">
                                        <x-confirmation-dialog show="showConfirmReminderDay">
                                            <x-slot:title>
                                                {{ __('Are you sure you want to move your saving reminders to this day? Your pending savings will be given new dates.') }}
                                            </x-slot>

                                            <x-slot:actions>
                                                <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                                                    <x-danger-button
                                                        @click="$refs.reminderDayForm.submit(); showConfirmReminderDay = false;"
                                                        class="w-[200px] sm:w-auto justify-center sm:justify-start"
                                                    >
                                                        {{ __('Yes, proceed') }}
                                                    </x-danger-button>

                                                    <x-secondary-button
                                                        @click="showConfirmReminderDay = false"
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
                        @endif

                    </div>

                    @include('partials.piggy-bank-delete', ['piggyBank' => $piggyBank])
                </div>
            </div>
        </div>
    </div>

    <script>
        window.piggyBankTranslations = {
            active: "{{ __('active') }}",
            paused: "{{ __('paused') }}",
            done: "{{ __('done') }}",
            cancelled: "{{ __('cancelled') }}",
            success: "{{ __('success') }}",
            info: "{{ __('info') }}",
            goal_completed: "{{ __('You have successfully completed your savings goal.') }}",
            paused_message: "{{ __('paused_message') }}",
            confirm_pause: "{{ __('Are you sure you want to pause this piggy bank?') }}",
            confirm_cancel: "{{ __('Are you sure you want to cancel this piggy bank?') }}",
            confirm_cancel_paused: "{{ __('Are you sure you want to cancel this paused piggy bank?') }}",
            confirm_resume: "{!! __('Are you sure you want to resume this piggy bank? Dates in your saving schedule may be updated if you proceed.') !!}",
            piggy_bank_cancelled: "{{ __('Piggy bank has been cancelled.') }}",
            saving_marked_as_saved: "{{ __('You successfully marked your saving as saved.') }}",
            saving_marked_as_unsaved: "{{ __('You successfully marked your scheduled saving as pending.') }}",
            error: "{{ __('error') }}",
            invalid_amount_decimal: "{{ __('invalid_amount_decimal') }}",
            invalid_amount_integer: "{{ __('invalid_amount_integer') }}",
            session_expired_reload: "{{ __('session_expired_reload') }}",
            saving_status_update_failed: "{{ __('saving_status_update_failed') }}",
            savings_update_failed: "{{ __('savings_update_failed') }}",
            selection_load_failed: "{{ __('selection_load_failed') }}",
            skip_failed: "{{ __('skip_failed') }}",
            savings_mark_saved_failed: "{{ __('savings_mark_saved_failed') }}",
            piggy_bank_status_update_failed: "{{ __('piggy_bank_status_update_failed') }}",
        };
    </script>



    @vite(['resources/js/scheduled-savings.js'])

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const toggle = document.getElementById('savingsGuideToggle');
            const container = document.getElementById('savingsGuideContainer');
            const toggleText = document.getElementById('savingsToggleText');
            const toggleIcon = document.getElementById('savingsToggleIcon');

            if (toggle && container) {
                toggle.addEventListener('click', function() {
                    if (container.classList.contains('hidden')) {
                        container.classList.remove('hidden');
                        toggleText.textContent = '{{ __("Hide Guide") }}';
                        toggleIcon.style.transform = 'rotate(180deg)';
                    } else {
                        container.classList.add('hidden');
                        toggleText.textContent = '{{ __("Show Guide") }}';
                        toggleIcon.style.transform = 'rotate(0deg)';
                    }
                });
            }
        });
    </script>


</x-app-layout>

{{--
    "Change Your Plan" (#573): the saver changes either the amount per saving or the goal and
    sees the new plan before anything is saved. Every line of the preview comes from the
    server already formatted and translated (ReplanPresenter), so this page does no money or
    date arithmetic. The state lives in resources/js/replan-form.js.

    The three ids are looked up by setScheduleSettingsSectionsDisabled() in
    scheduled-savings.js, which locks and unlocks the section after an in-page status change
    and tells the form through the replan-lock event.

    Changing the goal is Premium (Decision 17): a saver who may not use it sees the lock panel
    in place of the field, the preview and the button, and no preview is requested.
--}}
@php
    $replanLocked = in_array($piggyBank->status, ['done', 'cancelled', 'paused']);
    $replanGoalFeature = \App\Enums\Feature::GoalChange;
    $replanCanChangeGoal = auth()->user()->canUse($replanGoalFeature);
    $replanHasPremium = \App\Helpers\PremiumHelper::includes(auth()->user());

    $replanSymbolFormatter = new \NumberFormatter(app()->getLocale(), \NumberFormatter::CURRENCY);
    $replanSymbolFormatter->setTextAttribute(\NumberFormatter::CURRENCY_CODE, $piggyBank->currency);
    $replanSymbol = $replanSymbolFormatter->getSymbol(\NumberFormatter::CURRENCY_SYMBOL);
@endphp

<div id="recalculate-section" class="mb-6 bg-orange-50 p-4 rounded-lg border-l-4 border-orange-400 {{ $replanLocked ? 'opacity-50' : '' }}"
     x-data="replanForm(@js([
         'previewUrl' => localizedRoute('localized.piggy-banks.replan-preview', ['piggy_id' => $piggyBank->id]),
         'writeUrl' => localizedRoute('localized.piggy-banks.replan', ['piggy_id' => $piggyBank->id]),
         'locked' => $replanLocked,
         'canChangeGoal' => $replanCanChangeGoal,
         'labels' => [
             'show' => __('Show Form'),
             'hide' => __('Hide Form'),
             'update' => __('replan.button.update'),
             'sessionExpired' => __('session_expired_reload'),
         ],
     ]))"
     @replan-lock.window="locked = $event.detail.locked"
     @replan-open.window="openFromLink()">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-3">
        <div class="flex items-center">
            <svg class="h-6 w-6 min-w-[1.5rem] text-orange-400 mr-2" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path fill-rule="evenodd" d="M4 2a1 1 0 011 1v2.101a7.002 7.002 0 0111.601 2.566 1 1 0 11-1.885.666A5.002 5.002 0 005.999 7H9a1 1 0 010 2H4a1 1 0 01-1-1V3a1 1 0 011-1zm.008 9.057a1 1 0 011.276.61A5.002 5.002 0 0014.001 13H11a1 1 0 110-2h5a1 1 0 011 1v5a1 1 0 11-2 0v-2.101a7.002 7.002 0 01-11.601-2.566 1 1 0 01.61-1.276z" clip-rule="evenodd" />
            </svg>
            <h3 class="text-lg font-medium text-orange-800 leading-snug">
                {{ __('replan.title') }}
            </h3>
        </div>
        <button
            type="button"
            id="toggle-recalculate"
            class="w-full sm:w-auto mt-3 sm:mt-0 inline-flex items-center justify-center px-4 py-2 text-sm font-medium rounded-md bg-white text-gray-700 border border-gray-200 shadow-xs transition-colors duration-200 {{ $replanLocked ? 'cursor-not-allowed' : 'cursor-pointer hover:bg-gray-100 hover:text-gray-800' }}"
            {{ $replanLocked ? 'disabled' : '' }}
            :aria-expanded="open.toString()"
            aria-controls="recalculate-collapsible"
            @click="toggle()"
        >
            <span id="toggle-recalculate-text" x-text="open ? labels.hide : labels.show">{{ __('Show Form') }}</span>
            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 ml-2 transition-transform" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
            </svg>
        </button>
    </div>

    <div id="recalculate-collapsible" class="hidden mt-4" :class="{ 'hidden': ! open }">
        <form class="flex flex-col gap-4" novalidate @submit.prevent="confirm()">
            <p class="text-sm text-orange-800">
                {{ __('replan.intro') }}
            </p>

            <div class="flex flex-col gap-1.5">
                <span id="replan-mode-label" class="text-sm font-medium text-gray-700">{{ __('replan.mode.label') }}</span>
                <div role="group" aria-labelledby="replan-mode-label" class="grid grid-cols-2 gap-[3px] rounded-md border border-gray-300 bg-white p-[3px]">
                    <button type="button"
                            class="min-h-10 rounded-sm px-2 text-sm leading-tight cursor-pointer disabled:cursor-not-allowed"
                            :class="mode === 'amount' ? 'bg-orange-700 font-semibold text-white' : 'bg-white font-medium text-gray-700 hover:bg-gray-50'"
                            :aria-pressed="(mode === 'amount').toString()"
                            {{ $replanLocked ? 'disabled' : '' }}
                            @click="setMode('amount')">
                        {{ __('replan.mode.amount') }}
                    </button>
                    <button type="button"
                            class="flex min-h-10 items-center justify-center gap-2 rounded-sm px-2 text-sm leading-tight cursor-pointer disabled:cursor-not-allowed"
                            :class="mode === 'goal' ? 'bg-orange-700 font-semibold text-white' : 'bg-white font-medium text-gray-700 hover:bg-gray-50'"
                            :aria-pressed="(mode === 'goal').toString()"
                            {{ $replanLocked ? 'disabled' : '' }}
                            @click="setMode('goal')">
                        {{ __('replan.row.goal') }}
                        @unless($replanHasPremium)
                            <x-feature-badge :feature="$replanGoalFeature" class="border border-white px-2" />
                        @endunless
                    </button>
                </div>
            </div>

            @unless($replanCanChangeGoal)
                {{-- The lock panel of a saver without Premium, in place of the field, the preview and the button --}}
                <div x-show="showsLock" x-cloak class="flex flex-col gap-3.5 rounded-lg border border-indigo-200 bg-white p-4">
                    <div class="flex items-center gap-3">
                        <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-indigo-100">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-[22px] text-indigo-700" aria-hidden="true">
                                <rect x="5" y="11" width="14" height="9" rx="2" /><path d="M8 11V8a4 4 0 018 0v3" />
                            </svg>
                        </span>
                        <h4 class="text-base font-semibold leading-[1.35] text-gray-900">{{ __('replan.lock.title') }}</h4>
                    </div>
                    <ul class="flex flex-col gap-2">
                        @foreach(['replan.lock.line_1', 'replan.lock.line_2', 'replan.lock.line_3'] as $replanLockLine)
                            <li class="flex items-start gap-2">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="mt-[3px] size-4 shrink-0 text-indigo-700" aria-hidden="true">
                                    <path d="M5 13l4 4L19 7" />
                                </svg>
                                <span class="text-sm leading-[1.45] text-gray-700">{{ __($replanLockLine) }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <x-premium.offer weight="button" />
                    <button type="button"
                            class="h-11 text-sm font-medium text-gray-600 hover:text-gray-800 cursor-pointer"
                            @click="setMode('amount')">
                        {{ __('account_check.not_now') }}
                    </button>
                    <p class="border-t border-gray-200 pt-3 text-center text-[13px] leading-[1.45] text-gray-600">{{ __('replan.lock.free') }}</p>
                </div>
            @endunless

            <div x-show="! showsLock" class="flex flex-col gap-4">
                <div class="flex flex-col gap-1">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <label for="replan-value" class="text-sm font-medium text-gray-700"
                               x-text="mode === 'goal' ? @js(__('replan.field.goal')) : @js(__('replan.field.amount'))">{{ __('replan.field.amount') }}</label>
                        <x-premium.included :feature="$replanGoalFeature" as="chip" x-show="mode === 'goal'" x-cloak />
                    </div>
                    <div class="relative">
                        <span class="pointer-events-none absolute left-3 top-[11px] text-base leading-[22px] text-gray-600" aria-hidden="true">{{ $replanSymbol }}</span>
                        <x-amount-input id="replan-value"
                                        name="value"
                                        :has-decimals="\App\Helpers\CurrencyHelper::hasDecimalPlaces($piggyBank->currency)"
                                        :disabled="$replanLocked"
                                        class="block h-11 w-full pr-3 text-base text-gray-900"
                                        style="padding-left: calc(20px + {{ mb_strlen($replanSymbol) }}ch)"
                                        aria-describedby="replan-helper"
                                        x-model="value"
                                        @input="onInput()" />
                    </div>
                    <span id="replan-helper" class="min-h-[18px] text-[13px] leading-[1.4] text-gray-600" x-text="helper"></span>
                </div>

                {{-- One polite region for what the server answers; the loading state is not announced --}}
                <div aria-live="polite" class="flex flex-col gap-4" :class="{ 'opacity-60': loading }">
                    <p x-show="error" x-cloak class="text-sm text-red-700" x-text="error"></p>

                    {{-- The plan changed between the preview and the confirmation: nothing was written, and this is the fresh preview --}}
                    <p x-show="notice" x-cloak class="rounded-md border border-orange-300 bg-orange-100 p-3 text-sm font-medium text-orange-900" x-text="notice"></p>

                    <template x-if="preview && preview.outcome === 'unchanged'">
                        <p class="rounded-lg border border-orange-200 bg-white p-3.5 text-sm font-medium text-gray-700" x-text="preview.unchanged"></p>
                    </template>

                    {{-- One bold sentence, the finish line, and the sentences a saver must not miss (Decisions R1 to R6) --}}
                    <template x-if="preview && preview.outcome === 'replanned'">
                        <div class="flex flex-col gap-2 rounded-lg border border-orange-200 bg-white p-3.5">
                            {{-- A div, not a p: the tooltip renders a div, which a p may not hold (#1139) --}}
                            <div class="text-[17px] font-semibold leading-[1.4] text-gray-900">
                                <span x-text="preview.sentence"></span>
                                <template x-if="preview.info">
                                    <x-info-tooltip class="ml-1 inline-block align-middle"
                                                    icon-class="text-orange-700 hover:text-orange-800"
                                                    bubble-class="w-64 px-3 font-normal leading-[1.45]"
                                                    fixed
                                                    :label="__('replan.info.label')">
                                        <span x-text="preview.info"></span>
                                    </x-info-tooltip>
                                </template>
                            </div>
                            {{-- inline-block: the orange part moves to the next line whole, so a count never
                                 stands apart from its unit ("1 / mois plus tard") (#1139) --}}
                            <p class="text-sm leading-[1.45] text-gray-700">
                                <span x-text="preview.finish.text"></span>
                                <span class="inline-block font-semibold text-orange-800" x-text="preview.finish.change"></span>
                            </p>

                            <template x-if="preview.notices.length > 0">
                                <div class="flex flex-col gap-1.5 border-t border-gray-200 pt-2.5">
                                    <template x-for="notice in preview.notices" :key="notice">
                                        <p class="text-[13px] leading-[1.45] text-orange-800" x-text="notice"></p>
                                    </template>
                                </div>
                            </template>

                            {{-- The full new schedule, asked from the server only when the saver opens it (Decision R7) --}}
                            <button type="button"
                                    class="flex min-h-11 items-center gap-1.5 self-start text-sm font-semibold text-orange-700 underline cursor-pointer hover:text-orange-800"
                                    :aria-expanded="listOpen.toString()"
                                    aria-controls="replan-list"
                                    @click="toggleList()">
                                <span x-text="listOpen ? preview.list.hide : preview.list.show"></span>
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="size-4 shrink-0 transition-transform" :class="{ 'rotate-180': listOpen }" aria-hidden="true">
                                    <path d="M19 9l-7 7-7-7" />
                                </svg>
                            </button>
                            {{-- aria-live="off": the box sits in the polite region, and a screen reader must not be read up to 1,000 rows when the list opens --}}
                            <div id="replan-list" class="flex flex-col gap-2" aria-live="off" x-show="listOpen && preview.rows" x-cloak>
                                {{-- Seven and a half rows of 41px: the half row shows that the list goes on (#1139).
                                     A longer list scrolls here and the page keeps its length --}}
                                <div class="max-h-[308px] overflow-y-auto" :class="{ 'pr-3': preview.rows_hint }" :tabindex="preview.rows_hint ? 0 : null">
                                    <template x-for="(row, index) in (preview.rows ?? [])" :key="index">
                                        <div class="flex justify-between gap-2 border-t border-gray-200 py-2.5">
                                            <span class="text-sm text-gray-900" x-text="row.date"></span>
                                            <span class="text-sm font-semibold text-gray-900" x-text="row.amount"></span>
                                        </div>
                                    </template>
                                    <template x-if="preview.rows_more">
                                        <p class="border-t border-gray-200 py-2.5 text-[13px] leading-[1.4] text-gray-600" x-text="preview.rows_more"></p>
                                    </template>
                                </div>
                                <template x-if="preview.rows_hint">
                                    <span class="text-xs text-gray-600" x-text="preview.rows_hint"></span>
                                </template>
                            </div>
                        </div>
                    </template>

                    <template x-if="preview && preview.outcome === 'completes'">
                        <div class="flex items-start gap-2.5 rounded-lg border border-green-300 bg-white p-3.5">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="mt-0.5 size-[22px] shrink-0 text-green-700" aria-hidden="true">
                                <circle cx="12" cy="12" r="9" /><path d="M8 12.5l2.5 2.5L16 9.5" />
                            </svg>
                            <div class="flex flex-col gap-2">
                                <p class="text-[17px] font-semibold leading-[1.4] text-green-900" x-text="preview.complete.title"></p>
                                <p class="text-sm leading-[1.45] text-gray-700" x-text="preview.complete.text"></p>
                            </div>
                        </div>
                    </template>
                </div>

                <button type="submit"
                        class="flex h-[46px] w-full items-center justify-center gap-2 rounded-md text-base font-medium text-white shadow-xs transition-colors duration-200 {{ $replanLocked ? 'bg-orange-300 cursor-not-allowed' : 'bg-orange-700 hover:bg-orange-800 cursor-pointer' }}"
                        :class="{ 'opacity-60': ! locked && ! canConfirm }"
                        data-own-disabled
                        disabled
                        :disabled="! canConfirm">
                    <svg x-show="! finishes" class="size-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path fill-rule="evenodd" d="M4 2a1 1 0 011 1v2.101a7.002 7.002 0 0111.601 2.566 1 1 0 11-1.885.666A5.002 5.002 0 005.999 7H9a1 1 0 010 2H4a1 1 0 01-1-1V3a1 1 0 011-1zm.008 9.057a1 1 0 011.276.61A5.002 5.002 0 0014.001 13H11a1 1 0 110-2h5a1 1 0 011 1v5a1 1 0 11-2 0v-2.101a7.002 7.002 0 01-11.601-2.566 1 1 0 01.61-1.276z" clip-rule="evenodd" />
                    </svg>
                    <svg x-show="finishes" x-cloak class="size-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M5 13l4 4L19 7" />
                    </svg>
                    <span x-text="preview ? preview.button : labels.update">{{ __('replan.button.update') }}</span>
                </button>
            </div>
        </form>
    </div>

    {{-- The confirmation holds its question, the preview's bold sentence and its finish line,
         or the two sentences of a completion, and the two buttons (Decision R10). Its confirm
         button is the section's orange, not the red of the other dialogs. --}}
    <template x-if="confirming">
        <x-confirmation-dialog show="confirming">
            <x-slot:title>
                <span class="block text-center text-xl font-semibold leading-[1.35] text-gray-900 text-balance sm:text-left" x-text="preview.confirm.title"></span>
            </x-slot>

            <x-slot:content>
                <div class="flex flex-col gap-1.5 text-center sm:text-left">
                    <p class="text-base font-semibold leading-[1.45] text-gray-900 text-balance" x-text="preview.confirm.sentence"></p>
                    <template x-if="preview.confirm.finish">
                        <p class="text-sm leading-[1.45] text-gray-700 text-balance">
                            {{-- inline-block on both parts: each moves to a line of its own whole, so neither
                                 the date nor the orange part breaks inside (#1139) --}}
                            <span class="inline-block" x-text="preview.confirm.finish.text"></span>
                            <span class="inline-block font-semibold text-orange-800" x-text="preview.confirm.finish.change"></span>
                        </p>
                    </template>
                    <template x-if="preview.confirm.text">
                        <p class="text-sm leading-[1.45] text-gray-700 text-balance" x-text="preview.confirm.text"></p>
                    </template>
                </div>
            </x-slot:content>

            <x-slot:actions>
                <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                    <button type="button"
                            class="inline-flex w-[240px] items-center justify-center rounded-md border border-transparent bg-orange-700 px-4 py-2 text-xs font-semibold uppercase tracking-widest text-white transition duration-150 ease-in-out hover:bg-orange-800 active:bg-orange-900 focus:outline-hidden focus:ring-2 focus:ring-orange-700 focus:ring-offset-2 disabled:opacity-50 cursor-pointer disabled:cursor-not-allowed sm:w-auto sm:justify-start"
                            :disabled="writing"
                            @click="write()"
                            x-text="preview.confirm.button"></button>

                    <x-secondary-button
                        @click="confirming = false"
                        x-bind:disabled="writing"
                        class="w-[240px] sm:w-auto justify-center sm:justify-start"
                    >
                        {{ __('No, cancel') }}
                    </x-secondary-button>
                </div>
            </x-slot:actions>
        </x-confirmation-dialog>
    </template>
</div>

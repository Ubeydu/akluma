<div id="schedule-container" class="rounded-lg p-4 border border-gray-200" data-piggy-bank-status="{{ $piggyBank->status }}">

    @include('partials.schedule-forecast')

    {{-- The money card's figures (#865). The card sits outside this partial, so syncMoneyCard() copies these in after every reload. --}}
    @php
        $moneyCardChip = $piggyBank->nextSavingChip();
        // The card's progress bar (#584). The same colour map as in show.blade.php: the status can change without a reload.
        $moneyCardProgressColors = [
            'active' => 'bg-green-500',
            'paused' => 'bg-yellow-500',
            'done' => 'bg-blue-500',
            'cancelled' => 'bg-red-500',
        ];
        $moneyCardProgressPercent = $piggyBank->progressPercent();
    @endphp
    <div id="money-card-data" hidden
         data-total="{{ \App\Helpers\MoneyFormatHelper::format($piggyBank->balance, $piggyBank->currency) }}"
         data-goal="{{ \App\Helpers\MoneyFormatHelper::format($piggyBank->current_goal, $piggyBank->currency) }}"
         data-remaining="{{ \App\Helpers\MoneyFormatHelper::format($piggyBank->remaining_amount, $piggyBank->currency) }}"
         data-extra-savings="{{ $piggyBank->remaining_amount < 0 ? '1' : '' }}"
         data-percent="{{ $moneyCardProgressPercent }}"
         data-percent-text="{{ __('progress_percent_saved', ['percent' => $moneyCardProgressPercent]) }}"
         data-bar-class="{{ $moneyCardProgressColors[$piggyBank->status] ?? 'bg-indigo-500' }} h-full rounded-full"
         data-chip-value="{{ $moneyCardChip['value'] ?? '' }}"
         data-chip-label="{{ $moneyCardChip['label'] ?? '' }}"></div>

    @if($piggyBank->status === 'paused')
        <div class="mb-4 p-4 bg-yellow-50 border-l-4 border-yellow-400">
            <div class="flex">
                <div class="shrink-0">
                    <!-- Heroicon name: solid/exclamation -->
                    <svg class="h-5 w-5 text-yellow-400" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                    </svg>
                </div>
                <div class="ml-3">
                    <p class="text-base text-yellow-700">
                        {{ __('paused_message') }}
                    </p>
                </div>
            </div>
        </div>
    @endif

    @php
        // Calculate schedule statistics for active (non-archived) scheduled savings only
        $totalScheduledCount = $piggyBank->scheduledSavings()
            ->where('archived', false)
            ->count();

        $savedCount = $piggyBank->scheduledSavings()
            ->where('archived', false)
            ->where('status', 'saved')
            ->count();

        $pendingCount = $piggyBank->scheduledSavings()
            ->where('archived', false)
            ->where('status', 'pending')
            ->count();

        $skippedCount = $piggyBank->scheduledSavings()
            ->where('archived', false)
            ->where('status', 'skipped')
            ->count();

        // Skip (#572, #1034, #1048): ScheduledSavingSkipService::choices() decides per row whether
        // Skip shows and what it offers. Everything it and the dialog need is asked once here, so
        // no row runs a query of its own: the savings a spread would go onto, and the due savings
        // on every page, which are the "N" of "All N due".
        $skipService = app(\App\Services\ScheduledSavingSkipService::class);
        $skipToday = $skipService->today($piggyBank);
        $skipNotYetDue = $skipService->notYetDue($piggyBank, $skipToday);
        $notYetDueCount = $skipNotYetDue->count();
        $skipDue = $skipService->skippableDue($piggyBank, $skipToday);
        $skipGoalMinor = $skipService->toMinor((string) $piggyBank->current_goal);
        $skipBalanceMinor = $skipService->toMinor((string) $piggyBank->balance);
        $skipFinalSaving = $piggyBank->finalSaving();
        // The end date shows only while it is still ahead; a plan whose last date has passed shows none
        $skipEndDate = $skipFinalSaving && $skipFinalSaving->saving_date->toDateString() > $skipToday
            ? $skipFinalSaving->saving_date->translatedFormat('j F Y')
            : null;

        // Mark several as saved (#846): offered only while two or more savings can be picked
        $canMarkSeveral = $piggyBank->status === 'active' && $pendingCount >= 2;

        // Every pending saving is either due or not yet due, so this needs no query of its own
        $hasDue = $pendingCount > $notYetDueCount;
    @endphp

    <div class="mb-4">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
            <div>
                <h2 class="text-lg font-medium text-gray-900">{{ __('Saving Schedule') }}</h2>
            </div>
            <div class="flex flex-wrap gap-2 text-xs">
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full bg-gray-100 text-gray-800">
                    <span class="font-semibold">{{ __('Total') }}:</span>
                    <span class="ml-1">{{ $totalScheduledCount }}</span>
                </span>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full bg-green-100 text-green-800">
                    <span class="font-semibold">{{ __('Saved') }}:</span>
                    <span class="ml-1">{{ $savedCount }}</span>
                </span>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full bg-orange-100 text-orange-800">
                    <span class="font-semibold">{{ __('Pending') }}:</span>
                    <span class="ml-1">{{ $pendingCount }}</span>
                </span>
                @if($skippedCount > 0)
                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full bg-gray-200 text-gray-700">
                        <span class="font-semibold">{{ __('Skipped') }}:</span>
                        <span class="ml-1">{{ $skippedCount }}</span>
                    </span>
                @endif
            </div>
        </div>
    </div>

    <!-- Mark several as saved (#846). The page shows only what the preview endpoint returns, so it
         does no money arithmetic; a reload of this partial ends selection mode. -->
    <div x-data="{
        selecting: false,
        selected: [],
        preview: null,
        loading: false,
        showMarkSeveralDialog: false,
        requestNumber: 0,
        piggyBankId: {{ $piggyBank->id }},
        previewUrl: @js(localizedRoute('localized.piggy-banks.mark-several-saved.preview', ['piggy_id' => $piggyBank->id])),
        saveUrl: @js(localizedRoute('localized.piggy-banks.mark-several-saved', ['piggy_id' => $piggyBank->id])),
        noneSelected: @js(__('mark_several_selected_many', ['count' => 0])),

        isSelected(id) {
            return this.selected.includes(id);
        },

        toggle(id, checked) {
            this.selected = checked ? [...this.selected, id] : this.selected.filter(other => other !== id);
            this.refresh({ saving_ids: this.selected });
        },

        async refresh(body) {
            const requestNumber = ++this.requestNumber;

            if (!body.up_to_today && body.saving_ids.length === 0) {
                this.preview = null;
                this.loading = false;
                return;
            }

            this.loading = true;
            const data = await fetchMarkSeveralPreview(this.previewUrl, body, this.piggyBankId);

            // A newer pick was made while this one loaded, so its answer is out of date
            if (requestNumber !== this.requestNumber) {
                return;
            }

            this.loading = false;
            if (data) {
                this.selected = data.ids;
                this.preview = data.count > 0 ? data : null;
            }
        },

        cancel() {
            this.requestNumber++;
            this.selecting = false;
            this.selected = [];
            this.preview = null;
            this.loading = false;
        },

        async confirm() {
            this.showMarkSeveralDialog = false;
            await performMarkSeveral(this.saveUrl, this.selected, this.piggyBankId);
        }
    }" :data-selecting="selecting ? 'true' : 'false'">

    @if($canMarkSeveral)
        <div class="mb-4">
            <button type="button"
                    x-show="!selecting"
                    @click="selecting = true"
                    class="inline-flex min-h-11 w-full sm:w-auto items-center justify-center gap-2 rounded-md border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 shadow-xs cursor-pointer">
                <svg class="size-5 text-blue-600" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M3.5 6.5l1.5 1.5 3-3M3.5 12.5l1.5 1.5 3-3M3.5 18.5l1.5 1.5 3-3M11 7h9M11 13h9M11 19h9"></path></svg>
                {{ __('mark_several_button') }}
            </button>

            <!-- With nothing due there is no link, so the sentence shares Cancel's row -->
            <div x-show="selecting" x-cloak class="rounded-lg border border-blue-200 bg-blue-50 px-3 {{ $hasDue ? 'pt-3 pb-1' : 'py-2' }}">
                @if($hasDue)
                    <p class="text-sm font-semibold text-blue-900">{{ __('mark_several_intro') }}</p>
                @endif
                <div class="flex items-center justify-between gap-3">
                    @if($hasDue)
                        <button type="button" @click="refresh({ up_to_today: true, saving_ids: selected })" class="min-h-11 text-sm font-semibold text-blue-700 underline cursor-pointer">
                            {{ __('mark_several_select_due') }}
                        </button>
                    @else
                        <p class="text-sm font-semibold text-blue-900">{{ __('mark_several_intro') }}</p>
                    @endif
                    <button type="button" @click="cancel()" class="inline-flex min-h-11 items-center rounded-md border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 shadow-xs cursor-pointer">
                        {{ __('Cancel') }}
                    </button>
                </div>
            </div>
        </div>
    @endif

    <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 {{ in_array($piggyBank->status, ['paused', 'cancelled', 'done']) ? 'opacity-50' : '' }}">
            <thead class="bg-gray-50">
            <tr>
                <th scope="col" class="pl-4 pr-1 py-3 text-left text-xs font-medium text-gray-500 tracking-wider whitespace-nowrap" x-show="!selecting">
                    {{ __('in_piggy_bank') }}
                </th>
                @if($canMarkSeveral)
                    <th scope="col" x-show="selecting" x-cloak class="pl-4 pr-1 py-3">
                        <span class="sr-only">{{ __('mark_several_select_column') }}</span>
                    </th>
                @endif
                <th scope="col" x-show="!selecting" class="px-1 py-3 text-left text-xs font-medium text-gray-500 tracking-wider whitespace-nowrap">
                    {{ __('Skip') }}
                </th>
                <th scope="col" x-show="!selecting" class="px-1 py-3 text-left text-xs font-medium text-gray-500 tracking-wider whitespace-nowrap">
                    {{ __('Saving #') }}
                </th>
                <th scope="col" class="px-2 py-3 text-left text-xs font-medium text-gray-500 tracking-wider">
                    {{ __('Date') }}
                </th>
                <th scope="col" class="px-2 py-3 text-left text-xs font-medium text-gray-500 tracking-wider">
                    {{ __('Amount') }}
                </th>
                <th scope="col" class="px-2 py-3 text-left text-xs font-medium text-gray-500 tracking-wider">
                    {{ __('Status') }}
                </th>
                <th scope="col" class="px-2 py-3 text-left text-xs font-medium text-gray-500 tracking-wider">
                    <span class="inline-flex items-center gap-1">
                        {{ __('Last Modified') }}
                        {{-- The table's scroll box cuts a bubble positioned inside it, so this one is placed against the viewport (#1116) --}}
                        <x-info-tooltip icon-class="text-gray-400 hover:text-gray-600"
                                        bubble-class="w-64 px-4" fixed
                                        bubble-style="max-width: calc(100vw - 1rem);"
                                        :text="__('Updated by user actions (marking as saved/pending) or system changes (schedule recalculations)')" />
                    </span>
                </th>
            </tr>
            </thead>
            <tbody class="bg-white divide-y divide-gray-200">
            @php
                $currencyHasDecimals = \App\Helpers\CurrencyHelper::hasDecimalPlaces($piggyBank->currency);
            @endphp
            @foreach(($scheduledSavings ?? $piggyBank->scheduledSavings()->paginate(50)->setPath(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))) as $saving)
                <tr class="{{ $saving->status === 'saved' ? 'bg-green-50' : ($saving->status === 'skipped' ? 'bg-gray-50 text-gray-400' : 'bg-orange-50') }}"
                    @if($canMarkSeveral)
                        :class="{{ $saving->status === 'pending' ? "selecting && isSelected({$saving->id}) ? 'bg-blue-50!' : ''" : "selecting ? 'opacity-40' : ''" }}"
                    @endif>
                    <td class="pl-4 pr-1 py-4 whitespace-normal text-sm text-gray-900">
                        @if($saving->status === 'skipped')
                            <span class="text-gray-400">–</span>
                        @else
                        <input type="checkbox"
                               aria-label="{{ __('schedule_checkbox_label', ['number' => $saving->saving_number, 'date' => $saving->saving_date->translatedFormat('d F Y')]) }}"
                               class="scheduled-saving-checkbox rounded-sm border-gray-300 text-blue-600 shadow-xs focus:border-blue-300 focus:ring-3 focus:ring-blue-200 focus:ring-opacity-50 {{ in_array($piggyBank->status, ['paused', 'cancelled', 'done']) ? 'cursor-not-allowed' : 'cursor-pointer' }}"
                               {{ $saving->status === 'saved' ? 'checked' : '' }}
                               {{ in_array($piggyBank->status, ['paused', 'cancelled', 'done']) ? 'disabled' : '' }}
                               @if($canMarkSeveral && $saving->status === 'pending')
                                   :checked="selecting && isSelected({{ $saving->id }})"
                                   @change="selecting && toggle({{ $saving->id }}, $event.target.checked)"
                               @elseif($canMarkSeveral)
                                   :disabled="selecting"
                               @endif
                               data-saving-id="{{ $saving->id }}"
                               data-piggy-bank-id="{{ $piggyBank->id }}"
                               data-amount="{{ $saving->saved_amount ?? $saving->amount }}"
                               data-scheduled-amount="{{ $saving->amount }}"
                               data-currency-has-decimals="{{ $currencyHasDecimals ? '1' : '0' }}">
                        @endif
                    </td>
                    <td x-show="!selecting" class="px-1 py-4 whitespace-nowrap text-sm">
                        @if($saving->status === 'skipped')
                            <span class="text-gray-400">–</span>
                        @elseif($saving->status === 'pending' && $skipService->choices($piggyBank, $saving, $skipToday, $notYetDueCount) !== [])
                            <button type="button"
                                    class="scheduled-saving-skip-button inline-flex items-center px-3 py-0.5 rounded-full border border-gray-300 bg-white text-xs font-semibold text-gray-700 active:bg-gray-100 cursor-pointer"
                                    data-saving-id="{{ $saving->id }}"
                                    data-piggy-bank-id="{{ $piggyBank->id }}"
                                    data-skip-dialog="{{ json_encode($skipService->dialogFor($piggyBank, collect([$saving]), $saving, $skipNotYetDue, $skipDue, $skipToday, $skipGoalMinor, $skipBalanceMinor, $skipEndDate)) }}">
                                {{ __('Skip') }}
                            </button>
                        @endif
                    </td>
                    <td x-show="!selecting" class="px-1 py-4 whitespace-normal text-sm font-medium text-gray-900">
                        {{ $saving->saving_number }}
                    </td>
                    <td class="px-2 py-4 whitespace-nowrap text-sm text-gray-500">
                        {{ $saving->saving_date->translatedFormat('d F Y') }}
                        {{-- In selection mode the Nr column hides, so the number moves here (#846) --}}
                        <span class="block text-xs text-gray-400">@if($canMarkSeveral)<span x-show="selecting" x-cloak>{{ __('Saving #') }} {{ $saving->saving_number }} · </span>@endif{{ $saving->saving_date->translatedFormat('l') }}</span>
                    </td>
                    <td class="px-2 py-4 whitespace-nowrap text-sm text-gray-900" data-saving-amount="{{ $saving->id }}">
                        @if($saving->status === 'saved')
                            {{ \App\Helpers\MoneyFormatHelper::format($saving->saved_amount ?? $saving->amount, $piggyBank->currency) }}
                        @elseif($saving->status === 'skipped')
                            <span class="line-through text-gray-400">{{ \App\Helpers\MoneyFormatHelper::format($saving->amount, $piggyBank->currency) }}</span>
                        @else
                            {{ \App\Helpers\MoneyFormatHelper::format($saving->amount, $piggyBank->currency) }}
                        @endif
                    </td>
                    <td class="px-2 py-4 whitespace-nowrap text-sm text-gray-500">
                        {{ __(strtolower($saving->status)) }}
                    </td>
                    <td class="px-2 py-4 whitespace-nowrap text-sm text-gray-500">
                        {{ $saving->last_modified_at?->timezone(auth()->user()->timezone ?? 'UTC')->locale(app()->getLocale())->isoFormat('L LT') ?? '-' }}
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>


    <div class="mt-4">
        {{ ($scheduledSavings ?? $piggyBank->scheduledSavings()->paginate(50)->setPath(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id])))->links() }}
    </div>

    @if($canMarkSeveral)
        <!-- Keeps the end of the page clear of the bottom bar while selecting -->
        <div x-show="selecting" x-cloak class="h-20"></div>

        <div x-show="selecting" x-cloak class="fixed inset-x-0 bottom-0 z-40 border-t border-gray-200 bg-white px-4 pt-3 pb-4">
            <div class="mx-auto flex max-w-7xl items-center justify-between gap-3">
                <div class="flex flex-col">
                    <span class="text-sm font-semibold text-gray-900" x-text="preview ? preview.selected : noneSelected"></span>
                    <span x-show="preview" class="text-sm text-gray-600" x-text="preview?.total"></span>
                </div>
                <button type="button"
                        :disabled="!preview || loading"
                        @click="showMarkSeveralDialog = true"
                        class="inline-flex min-h-11 items-center justify-center rounded-md border border-transparent bg-green-600 px-4 font-semibold text-xs text-white uppercase tracking-widest cursor-pointer hover:bg-green-700 focus:outline-none focus:ring-2 focus:ring-green-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50">
                    {{ __('mark_several_submit') }}
                </button>
            </div>
        </div>

        <template x-if="showMarkSeveralDialog">
            <x-confirmation-dialog show="showMarkSeveralDialog">
                <x-slot:title>
                    <span class="flex items-center gap-2">
                        <span class="flex items-center justify-center w-8 h-8 rounded-full bg-green-100">
                            <svg class="w-5 h-5 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                        </span>
                        <span class="font-semibold text-gray-900" x-text="preview.title"></span>
                    </span>
                </x-slot>

                <x-slot:content>
                    <div class="rounded-lg bg-gray-50 px-4 py-1 text-left text-sm divide-y divide-gray-200">
                        <template x-for="row in preview.rows">
                            <div class="flex justify-between gap-3 py-2">
                                <span class="text-gray-500" x-text="row[0]"></span>
                                <span class="text-right font-semibold text-gray-900" x-text="row[1]"></span>
                            </div>
                        </template>
                        <div class="flex justify-between gap-3 py-2">
                            <span class="font-semibold text-gray-900" x-text="preview.total_row[0]"></span>
                            <span class="text-right font-semibold text-gray-900" x-text="preview.total_row[1]"></span>
                        </div>
                    </div>
                    <p class="mt-3 text-sm text-gray-600">{{ __('mark_several_note') }}</p>
                </x-slot:content>

                <x-slot:actions>
                    <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                        <button type="button"
                                @click="confirm()"
                                class="w-[200px] sm:w-auto justify-center cursor-pointer inline-flex items-center px-4 py-2 bg-green-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-green-700 focus:bg-green-700 active:bg-green-800 focus:outline-none focus:ring-2 focus:ring-green-500 focus:ring-offset-2 transition ease-in-out duration-150">
                            {{ __('mark_several_confirm') }}
                        </button>

                        <x-secondary-button
                            @click="showMarkSeveralDialog = false"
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

    <!-- Skip dialog (#572, #1034, #1048): opened by the delegated click handler in scheduled-savings.js
         with the tapped saving's own dialog. Everything shown comes from
         ScheduledSavingSkipService::dialogFor(), so the page does no money arithmetic: "All N due",
         the list and each pick ask the preview endpoint and replace the dialog. A tab opened before
         #1048 shipped keeps its old bundle and gets this markup on its next reload, so every call
         into the bundle first checks that the new functions exist. -->
    <div x-data="{
        showSkipDialog: false,
        piggyBankId: {{ $piggyBank->id }},
        previewUrl: @js(localizedRoute('localized.piggy-banks.skip-savings.preview', ['piggy_id' => $piggyBank->id])),
        skipUrl: @js(localizedRoute('localized.piggy-banks.skip-savings', ['piggy_id' => $piggyBank->id])),
        reloadMessage: @js(__('session_expired_reload')),
        initial: null,
        dialog: null,
        choice: null,
        listOpen: false,
        loading: false,
        requestNumber: 0,

        openDialog(detail) {
            this.requestNumber++;
            this.initial = detail.dialog;
            this.dialog = detail.dialog;
            this.choice = this.dialog.options[0].value;
            this.listOpen = false;
            this.loading = false;
            this.showSkipDialog = true;
        },

        // Keeps the saver's choice when the new dialog still offers it
        setDialog(dialog) {
            this.dialog = dialog;
            if (!dialog.options.some(option => option.value === this.choice)) {
                this.choice = dialog.options[0].value;
            }
        },

        bundleIsCurrent() {
            if (typeof window.fetchSkipPreview === 'function' && typeof window.performSkipSeveral === 'function') {
                return true;
            }

            this.showSkipDialog = false;
            showFlashMessage(this.reloadMessage, 'error');

            return false;
        },

        onlyThisOne() {
            this.requestNumber++;
            this.loading = false;
            this.listOpen = false;
            this.setDialog(this.initial);
        },

        toggleList() {
            if (this.listOpen) {
                this.listOpen = false;
                return;
            }

            this.listOpen = true;
            this.refresh({ saving_ids: this.dialog.ids });
        },

        toggleRow(row) {
            this.refresh({
                saving_ids: row.picked ? this.dialog.ids.filter(id => id !== row.id) : [...this.dialog.ids, row.id]
            });
        },

        async refresh(body) {
            if (!this.bundleIsCurrent()) {
                return;
            }

            const requestNumber = ++this.requestNumber;
            this.loading = true;
            const data = await fetchSkipPreview(this.previewUrl, { anchor_id: this.dialog.anchor_id, with_list: this.listOpen, ...body }, this.piggyBankId);

            // A newer pick was made while this one loaded, so its answer is out of date
            if (requestNumber !== this.requestNumber) {
                return;
            }

            this.loading = false;
            if (data) {
                this.setDialog(data);
            } else {
                this.showSkipDialog = false;
            }
        },

        async confirmSkip() {
            if (!this.bundleIsCurrent()) {
                return;
            }

            this.showSkipDialog = false;
            await performSkipSeveral(this.skipUrl, this.dialog.ids, this.choice, this.piggyBankId);
        }
    }" @open-skip-dialog.window="openDialog($event.detail)">
        <template x-if="showSkipDialog">
            <x-confirmation-dialog show="showSkipDialog">
                <x-slot:title>
                    <span id="skip-dialog-title" class="block font-semibold text-gray-900" x-text="dialog.title"></span>
                    <span id="skip-dialog-amount" class="block whitespace-nowrap text-gray-600" x-text="dialog.amount"></span>
                </x-slot>

                <x-slot:content>
                    <template x-if="dialog.scope">
                        <div id="skip-dialog-scope" class="mb-4 flex flex-col gap-1">
                            <template x-if="dialog.scope.all_label">
                                <div class="grid grid-cols-2 gap-1 rounded-lg bg-gray-100 p-1">
                                    <button type="button"
                                            @click="onlyThisOne()"
                                            :aria-pressed="(dialog.scope.mode === 'one').toString()"
                                            class="min-h-11 cursor-pointer rounded-md px-2 text-sm font-semibold"
                                            :class="dialog.scope.mode === 'one' ? 'bg-gray-900 text-white' : 'text-gray-700'">
                                        {{ __('skip_scope_one') }}
                                    </button>
                                    <button type="button"
                                            @click="refresh({ all_due: true })"
                                            :aria-pressed="(dialog.scope.mode === 'all').toString()"
                                            class="min-h-11 cursor-pointer rounded-md px-2 text-sm font-semibold"
                                            :class="dialog.scope.mode === 'all' ? 'bg-gray-900 text-white' : 'text-gray-700'"
                                            x-text="dialog.scope.all_label"></button>
                                </div>
                            </template>

                            <div class="flex items-center gap-3" :class="listOpen ? 'justify-between' : 'justify-center'">
                                <span x-show="listOpen" class="text-sm text-gray-600" x-text="dialog.scope.chosen"></span>
                                <button type="button"
                                        @click="toggleList()"
                                        :aria-expanded="listOpen.toString()"
                                        class="min-h-11 cursor-pointer text-sm font-semibold text-blue-700 underline"
                                        x-text="listOpen ? dialog.scope.hide : dialog.scope.link"></button>
                            </div>

                            <div x-show="listOpen && dialog.list" class="max-h-52 overflow-y-auto border-y border-gray-200 divide-y divide-gray-200">
                                <template x-for="row in (dialog.list || [])" :key="row.id">
                                    <div class="flex items-center justify-between gap-3 py-2 pr-3 text-left">
                                        <span class="flex flex-col">
                                            <span class="text-sm text-gray-900" x-text="row.label"></span>
                                            <span class="whitespace-nowrap text-sm text-gray-600" x-text="row.amount"></span>
                                        </span>
                                        <span x-show="row.fixed" class="px-3 text-sm font-semibold text-gray-700">{{ __('skip_list_fixed') }}</span>
                                        <button type="button"
                                                x-show="!row.fixed"
                                                @click="toggleRow(row)"
                                                :disabled="loading || (!row.picked && !row.addable)"
                                                :aria-pressed="row.picked.toString()"
                                                class="inline-flex min-h-9 shrink-0 cursor-pointer items-center gap-1 rounded-full border px-3 text-xs font-semibold disabled:cursor-not-allowed disabled:opacity-40"
                                                :class="row.picked ? 'border-gray-900 bg-gray-900 text-white' : 'border-gray-300 bg-white text-gray-700'">
                                            <svg x-show="row.picked" class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 13l4 4L19 7" /></svg>
                                            <span x-text="row.picked ? @js(__('skip_list_added')) : @js(__('skip_list_add'))"></span>
                                        </button>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>

                    <!-- The label covers only the option's title: the "new amounts" link sits inside
                         the card and must not select the radio. -->
                    <fieldset class="flex flex-col gap-3 text-left" aria-labelledby="skip-dialog-title">
                        <template x-for="option in dialog.options" :key="option.value">
                            <div class="flex gap-3 rounded-lg border p-3"
                                 :class="choice === option.value ? 'border-2 border-blue-600 bg-blue-50 p-[11px]' : 'border-gray-300'">
                                <input type="radio" name="skip-choice" class="mt-0.5 shrink-0 cursor-pointer text-blue-600 focus:ring-blue-500"
                                       :id="'skip-choice-' + option.value" :value="option.value" x-model="choice">
                                <div class="flex min-w-0 flex-1 flex-col gap-1">
                                    <label :for="'skip-choice-' + option.value" class="cursor-pointer text-sm font-semibold text-gray-900" x-text="option.label"></label>
                                    <x-spread-amounts detail="option.detail" />
                                    <span class="text-sm text-gray-600" x-text="option.goal"></span>
                                    <template x-if="option.ends">
                                        <span class="text-sm text-gray-600" x-text="option.ends"></span>
                                    </template>
                                    <template x-if="option.completes">
                                        <span class="text-sm text-gray-600" x-text="option.completes"></span>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </fieldset>
                </x-slot:content>

                <x-slot:actions>
                    <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                        <x-danger-button
                            @click="confirmSkip()"
                            ::disabled="loading"
                            class="w-[200px] sm:w-auto justify-center sm:justify-start disabled:opacity-50"
                        >
                            <span x-text="dialog.confirm"></span>
                        </x-danger-button>

                        <x-secondary-button
                            @click="showSkipDialog = false"
                            class="w-[200px] sm:w-auto justify-center sm:justify-start"
                        >
                            {{ __('No, cancel') }}
                        </x-secondary-button>
                    </div>
                </x-slot:actions>
            </x-confirmation-dialog>
        </template>
    </div>

    <!-- Save Amount Confirmation Dialog -->
    <div x-data="{
        showDialog: false,
        savingId: null,
        piggyBankId: null,
        amount: '',
        currencyHasDecimals: true,

        openDialog(detail) {
            this.savingId = detail.savingId;
            this.piggyBankId = detail.piggyBankId;
            this.currencyHasDecimals = detail.currencyHasDecimals;
            this.amount = this.currencyHasDecimals
                ? detail.scheduledAmount
                : Math.floor(detail.scheduledAmount);
            this.showDialog = true;

            this.$nextTick(() => {
                const input = document.getElementById('save-amount-input');
                if (input) {
                    input.focus();
                    input.select();
                }
            });
        },

        cancelSave() {
            this.showDialog = false;
        },

        async confirmSave() {
            const amount = parseFloat(this.amount);
            const minAmount = this.currencyHasDecimals ? 0.01 : 1;

            if (isNaN(amount) || amount < minAmount) {
                const errorMsg = this.currencyHasDecimals
                    ? (window.piggyBankTranslations?.invalid_amount_decimal || 'Please enter a valid amount (minimum 0.01)')
                    : (window.piggyBankTranslations?.invalid_amount_integer || 'Please enter a valid whole number (minimum 1)');
                showFlashMessage(errorMsg, 'error');
                return;
            }

            if (!this.currencyHasDecimals && !Number.isInteger(amount)) {
                showFlashMessage(window.piggyBankTranslations?.invalid_amount_integer || 'Please enter a valid whole number (minimum 1)', 'error');
                return;
            }

            this.showDialog = false;
            await performScheduledSave(null, this.savingId, this.piggyBankId, 'saved', amount);
        }
    }" @open-save-dialog.window="openDialog($event.detail)">
        <x-confirmation-dialog show="showDialog">
            <x-slot:title>
                <span class="flex items-center gap-2">
                    <span class="flex items-center justify-center w-8 h-8 rounded-full bg-green-100">
                        <svg class="w-5 h-5 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                        </svg>
                    </span>
                    <span class="font-semibold text-gray-900">{{ __('Mark as Saved') }}</span>
                </span>
            </x-slot:title>
            <x-slot:content>
                <label for="save-amount-input" class="block text-sm font-medium text-gray-700 mb-2">
                    {{ __('How much did you save?') }}
                </label>
                <div class="flex">
                    <span class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-gray-50 text-gray-600 text-sm font-medium">
                        {{ $piggyBank->currency }}
                    </span>
                    <input type="number"
                           id="save-amount-input"
                           x-model="amount"
                           :min="currencyHasDecimals ? '0.01' : '1'"
                           :step="currencyHasDecimals ? '0.01' : '1'"
                           class="flex-1 px-3 py-2 text-lg border border-gray-300 rounded-r-md shadow-sm focus:ring-green-500 focus:border-green-500"
                           @keydown.enter.prevent="confirmSave()"
                           @keypress="if (!currencyHasDecimals && (event.key === '.' || event.key === ',')) event.preventDefault()"
                           @paste="if (!currencyHasDecimals) { const text = event.clipboardData.getData('text'); if (!/^\d+$/.test(text)) event.preventDefault(); }">
                </div>
            </x-slot:content>
            <x-slot:actions>
                <div class="flex justify-end gap-3">
                    <x-secondary-button @click="cancelSave()">
                        {{ __('Cancel') }}
                    </x-secondary-button>
                    <button type="button"
                            @click="confirmSave()"
                            class="cursor-pointer inline-flex items-center px-4 py-2 bg-green-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-green-700 focus:bg-green-700 active:bg-green-800 focus:outline-none focus:ring-2 focus:ring-green-500 focus:ring-offset-2 transition ease-in-out duration-150">
                        {{ __('Save') }}
                    </button>
                </div>
            </x-slot:actions>
        </x-confirmation-dialog>
    </div>

</div>

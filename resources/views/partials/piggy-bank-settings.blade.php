{{--
    The piggy bank's editable settings on both detail pages (#594): name, details, the classic
    target, the classic date to aim for (#1104) and the vault. Modelled on the profile Income card: at rest it shows plain text and
    an Edit button, so nothing looks like a form; Edit swaps in real inputs with Save and
    Cancel. Cancel resets the inputs and returns to the text view without a reload. A save
    refused by validation comes back with the card already open, so the typed values and the
    errors are in front of the user.

    On a done or cancelled piggy bank the target, the date and the vault are locked. Their
    inputs are disabled and therefore not submitted, which PiggyBankController::update() reads
    as "unchanged".

    The date input carries a min (the editor's tomorrow) only while the stored date is empty
    or still ahead. With a stored date of today or earlier, a min would make the browser block
    every save of the card, a rename included; update() accepts an unchanged date as it is.

    The "date has passed" line on the classic page (partials/classic-date-passed.blade.php)
    dispatches classic-date-edit on the window. The card then opens in edit, brings the date
    field into view and focuses it.

    "Remove date" under the date field empties it, because a phone's date picker has no Clear
    button (#1116). Its state, hasTargetDate, lives on the card's root: a scope of its own
    around the input would take the targetDateInput ref away from the handler above. Cancel
    and pageshow re-read the field, since a form reset and a browser restore fire no input
    event. A done or cancelled piggy bank does not render the button.
--}}
@php
    $settingsLocked = in_array($piggyBank->status, ['cancelled', 'done']);
    $settingsHaveErrors = $errors->hasAny(['name', 'details', 'classic_target', 'classic_target_date', 'vault_id', ...\App\Models\PiggyBank::CLASSIC_REMINDER_FIELDS]);
    $settingsHasDecimals = \App\Helpers\CurrencyHelper::hasDecimalPlaces($piggyBank->currency);
    $userVaults = auth()->user()->vaults;
    // A member edits the name, details, target and date only; the reminder and the vault stay the owner's (#576)
    $settingsIsOwner = auth()->id() === $piggyBank->user_id;
    // A shared piggy bank cannot be in a vault (#576)
    $vaultLockedByShare = $piggyBank->isShared();
@endphp

<section class="rounded-lg border border-gray-200 p-4 sm:p-6"
         x-data="{
            editing: {{ $settingsHaveErrors ? 'true' : 'false' }},
            showVaultWarning: false,
            isStatusDisabled: {{ $settingsLocked ? 'true' : 'false' }},
            reminderMissing: null,
            hasTargetDate: @js(filled(old('classic_target_date', $piggyBank->classic_target_date?->toDateString()))),
            missingMessages: {{ \Illuminate\Support\Js::from([
                'both' => __('classic_reminder_missing_both'),
                'amount' => __('classic_reminder_missing_amount'),
                'day' => __('classic_reminder_missing_day'),
                'over_target' => __('classic_reminder_fix_over_target'),
            ]) }},
         }"
         @reminder-missing.window="reminderMissing = $event.detail.missing"
         @pageshow.window="hasTargetDate = !! $refs.targetDateInput?.value"
         @classic-date-edit.window="editing = true; $nextTick(() => { $refs.targetDateInput?.scrollIntoView({ block: 'center' }); $refs.targetDateInput?.focus({ preventScroll: true }) })">

    <div class="flex items-center justify-between gap-2">
        <h2 class="text-base font-semibold text-gray-900">{{ __('piggy_bank_settings_title') }}</h2>
        <x-secondary-button type="button" class="shrink-0" x-show="!editing" @click="editing = true">
            {{ __('Edit') }}
        </x-secondary-button>
    </div>

    {{-- At rest: labels above values on a phone, side by side from sm up --}}
    <dl x-show="!editing" class="mt-4 space-y-4">
        <div class="sm:grid sm:grid-cols-3 sm:gap-4">
            <dt class="text-sm font-medium text-gray-500">{{ __('Piggy Bank Name') }}</dt>
            <dd class="mt-1 sm:mt-0 sm:col-span-2 text-base text-gray-900 break-words">{{ $piggyBank->name }}</dd>
        </div>

        <div class="sm:grid sm:grid-cols-3 sm:gap-4">
            <dt class="text-sm font-medium text-gray-500">{{ __('Details') }}</dt>
            <dd class="mt-1 sm:mt-0 sm:col-span-2 text-base break-words whitespace-pre-line {{ $piggyBank->details ? 'text-gray-900' : 'text-gray-500 italic' }}">{{ $piggyBank->details ?: __('piggy_bank_settings_no_details') }}</dd>
        </div>

        @unless($piggyBank->isClassic())
            {{-- The goal of a scheduled piggy bank is shown here and changed only in "Change Your
                 Plan" (#573): the link opens that form and scrolls to it. The row is not part of
                 the edit form, and a paused, done or cancelled piggy bank shows it without the link.
                 A done or cancelled one shows the goal alone (#1139), since no saving is coming. --}}
            @php
                $settingsFinished = in_array($piggyBank->status, ['done', 'cancelled']);
                $settingsUsualAmount = $piggyBank->usualSavingAmount();
                $settingsAmountRange = $piggyBank->pendingSavingAmountRange();
                $settingsGoal = \App\Helpers\MoneyFormatHelper::format($piggyBank->current_goal, $piggyBank->currency);
            @endphp
            <div class="-mx-3 rounded-md bg-orange-50 px-3 py-2.5 sm:grid sm:grid-cols-3 sm:gap-4" data-settings-goal>
                <dt class="text-sm font-medium text-gray-500">{{ __('replan.row.goal') }}</dt>
                <dd class="mt-1 flex flex-col gap-0.5 sm:col-span-2 sm:mt-0">
                    <span class="text-base text-gray-900">
                        @if($settingsFinished)
                            {{ $settingsGoal }}
                        @elseif($settingsAmountRange !== null)
                            {{ __('replan.settings.goal_range', [
                                'goal' => $settingsGoal,
                                'low' => \App\Helpers\MoneyFormatHelper::format((float) $settingsAmountRange[0], $piggyBank->currency),
                                'high' => \App\Helpers\MoneyFormatHelper::format((float) $settingsAmountRange[1], $piggyBank->currency),
                            ]) }}
                        @else
                            {{ $settingsUsualAmount === null
                                ? $settingsGoal
                                : __('replan.settings.goal', ['goal' => $settingsGoal, 'amount' => \App\Helpers\MoneyFormatHelper::format((float) $settingsUsualAmount, $piggyBank->currency)]) }}
                        @endif
                    </span>
                    @if($piggyBank->status === 'active')
                        <a href="#recalculate-section"
                           class="inline-flex min-h-11 w-fit items-center gap-1.5 text-sm font-semibold text-orange-700 underline hover:text-orange-800"
                           @click.prevent="$dispatch('replan-open')">
                            {{ __('replan.settings.link') }}
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="size-4 shrink-0" aria-hidden="true">
                                <path d="M12 5v14M6 13l6 6 6-6" />
                            </svg>
                        </a>
                    @endif
                </dd>
            </div>
        @endunless

        @if($piggyBank->isClassic())
            <div class="sm:grid sm:grid-cols-3 sm:gap-4">
                <dt class="text-sm font-medium text-gray-500">{{ __('classic_target_edit_label') }}</dt>
                <dd class="mt-1 sm:mt-0 sm:col-span-2 text-base {{ $piggyBank->hasTarget() ? 'text-gray-900' : 'text-gray-500 italic' }}">
                    {{ $piggyBank->hasTarget() ? \App\Helpers\MoneyFormatHelper::format($piggyBank->current_goal, $piggyBank->currency) : __('piggy_bank_settings_no_target') }}
                </dd>
            </div>

            <div class="sm:grid sm:grid-cols-3 sm:gap-4">
                <dt class="text-sm font-medium text-gray-500">{{ __('classic_target_date_label') }}</dt>
                <dd class="mt-1 sm:mt-0 sm:col-span-2 text-base {{ $piggyBank->hasTargetDate() ? 'text-gray-900' : 'text-gray-500 italic' }}">
                    {{ $piggyBank->hasTargetDate() ? $piggyBank->classic_target_date->translatedFormat('j F Y') : __('piggy_bank_settings_no_date') }}
                </dd>
            </div>

            @if($settingsIsOwner)
            <div class="sm:grid sm:grid-cols-3 sm:gap-4">
                <dt class="text-sm font-medium text-gray-500">{{ __('classic_reminder_edit_label') }}</dt>
                <dd id="classic-reminder-summary" class="mt-1 sm:mt-0 sm:col-span-2 text-base {{ $piggyBank->classic_reminder_enabled ? 'text-gray-900' : 'text-gray-500 italic' }}">
                    {{ $piggyBank->classicReminderSummary() }}
                </dd>
            </div>
            @else
            {{-- A member reads the owner's reminder but cannot change it; only the owner is emailed (#576) --}}
            <div class="sm:grid sm:grid-cols-3 sm:gap-4" data-member-reminder>
                <dt class="text-sm font-medium text-gray-500">{{ __('classic_reminder_edit_label') }}</dt>
                <dd class="mt-1 sm:mt-0 sm:col-span-2 text-base {{ $piggyBank->classic_reminder_enabled ? 'text-gray-900' : 'text-gray-500 italic' }}">
                    {{ $piggyBank->classicReminderSummary() }}
                    @if($piggyBank->classic_reminder_enabled)
                        <span class="block text-sm text-gray-500">{{ __('share_reminder_owner_only', ['owner' => $piggyBank->user->name]) }}</span>
                    @endif
                </dd>
            </div>
            @endif
        @endif

        <div class="sm:grid sm:grid-cols-3 sm:gap-4">
            <dt class="text-sm font-medium text-gray-500">{{ __('Vault') }}</dt>
            <dd class="mt-1 sm:mt-0 sm:col-span-2 text-base {{ $piggyBank->vault ? 'text-gray-900' : 'text-gray-500 italic' }}">
                {{ $piggyBank->vault?->name ?? ($vaultLockedByShare ? __('share_vault_rest') : __('piggy_bank_settings_no_vault')) }}
            </dd>
        </div>
    </dl>

    <div x-show="!editing">
        @include('partials.timezone-device-hint', ['piggyBank' => $piggyBank])
    </div>

    <form x-show="editing" x-cloak x-ref="settingsForm"
          method="POST" action="{{ localizedRoute('localized.piggy-banks.update', ['piggy_id' => $piggyBank->id]) }}"
          class="mt-4 space-y-6">
        @csrf
        @method('PUT')

        <div>
            <x-input-label for="name" :value="__('Piggy Bank Name')" />
            <x-text-input id="name" name="name" type="text" class="mt-1 block w-full"
                          :value="old('name', $piggyBank->name)" required maxlength="255" />
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="details" :value="__('Details')" />
            <textarea id="details"
                      name="details"
                      maxlength="5000"
                      class="mt-1 block w-full border-gray-300 rounded-md shadow-xs"
                      rows="3">{{ old('details', $piggyBank->details) }}</textarea>
            <x-input-error :messages="$errors->get('details')" class="mt-2" />
        </div>

        @if($piggyBank->isClassic())
            @php
                // The column holds two decimals, and a zero-decimal currency's rule refuses "5000.00" on submit
                $storedTarget = $piggyBank->classic_target === null
                    ? ''
                    : ($settingsHasDecimals ? $piggyBank->classic_target : (string) (int) $piggyBank->classic_target);
            @endphp
            <div>
                <div class="flex items-center">
                    <x-input-label for="classic_target" :value="__('classic_target_edit_label')" />
                    <x-info-tooltip class="inline-block ml-1" icon-class="text-gray-600 hover:text-gray-800"
                                    bubble-class="w-48 px-3" edge-aware :text="__('classic_target_tooltip')" />
                </div>
                <div class="mt-1 flex items-center gap-2">
                    <x-amount-input id="classic_target" name="classic_target" class="block w-full sm:w-48"
                                    :has-decimals="$settingsHasDecimals"
                                    :disabled="$settingsLocked"
                                    value="{{ old('classic_target', $storedTarget) }}" />
                    <span class="text-sm text-gray-500">{{ $piggyBank->currency }}</span>
                </div>
                {{-- What Akluma understood, in the page's format; resources/js/amount-input.js fills it (#1139) --}}
                <p data-amount-echo-for="classic_target" data-currency="{{ $piggyBank->currency }}" class="mt-1 hidden text-base font-semibold text-blue-900" aria-live="polite"></p>
                <p class="text-gray-500 text-xs mt-1">{{ __('classic_target_hint') }}</p>
                <x-input-error :messages="$errors->get('classic_target')" class="mt-2" />
            </div>

            @php
                $storedTargetDate = $piggyBank->classic_target_date?->toDateString();
                $earliestTargetDate = app(\App\Services\SavingDayService::class)->tomorrow()->toDateString();
                $targetDateMin = $storedTargetDate === null || $storedTargetDate >= $earliestTargetDate ? $earliestTargetDate : null;
            @endphp
            <div>
                <div class="flex items-center">
                    <x-input-label for="classic_target_date" :value="__('classic_target_date_label')" />
                    <x-info-tooltip class="inline-block ml-1" icon-class="text-gray-600 hover:text-gray-800"
                                    bubble-class="w-48 px-3" edge-aware :text="__('classic_target_date_tooltip')" />
                </div>
                <div class="relative mt-1 w-full sm:w-64">
                    <input type="date" id="classic_target_date" name="classic_target_date" x-ref="targetDateInput"
                           @input="hasTargetDate = $el.value !== ''"
                           @change="hasTargetDate = $el.value !== ''"
                           class="block w-full border-gray-300 rounded-md shadow-xs focus:border-indigo-500 focus:ring-indigo-500 pointer-coarse:pr-10 pointer-coarse:[&::-webkit-calendar-picker-indicator]:opacity-0 {{ $settingsLocked ? 'cursor-not-allowed opacity-60' : '' }}"
                           @if($targetDateMin && ! $settingsLocked) min="{{ $targetDateMin }}" @endif
                           @disabled($settingsLocked)
                           value="{{ old('classic_target_date', $storedTargetDate) }}" />
                    <x-date-input-icon />
                </div>
                @unless($settingsLocked)
                    <button type="button" x-show="hasTargetDate" x-cloak
                            @click="$refs.targetDateInput.value = ''; hasTargetDate = false"
                            class="py-2 text-sm text-indigo-600 hover:text-indigo-800 underline cursor-pointer">
                        {{ __('classic_target_date_remove') }}
                    </button>
                @endunless
                <p class="text-gray-500 text-xs mt-1">{{ __('classic_target_date_hint') }}</p>
                <x-input-error :messages="$errors->get('classic_target_date')" class="mt-2" />
            </div>

            @php
                $storedReminderAmount = $piggyBank->classic_reminder_amount === null
                    ? ''
                    : ($settingsHasDecimals ? $piggyBank->classic_reminder_amount : (string) (int) $piggyBank->classic_reminder_amount);
            @endphp
            @if($settingsIsOwner)
            @include('partials.classic-reminder-fields', [
                'reminder' => [
                    'enabled' => old('classic_reminder_enabled', $piggyBank->classic_reminder_enabled ? '1' : '0') === '1',
                    'amount' => old('classic_reminder_amount', $storedReminderAmount),
                    'frequency' => old('classic_reminder_frequency', $piggyBank->classic_reminder_frequency),
                    'weekday' => old('classic_reminder_weekday', $piggyBank->reminder_weekday),
                    'day_of_month' => old('classic_reminder_day_of_month', $piggyBank->reminder_day_of_month),
                ],
                'currency' => $piggyBank->currency,
                'heading' => __('classic_reminder_edit_label'),
                'headingClass' => 'block font-medium text-sm text-gray-600',
                'disabled' => $settingsLocked,
            ])
            @endif
        @endif

        @if($settingsIsOwner)
        <div>
            <div class="flex items-center">
                <x-input-label for="vault_id" :value="__('Vault')"/>

                <x-info-tooltip class="inline-block ml-1" icon-class="text-gray-600 hover:text-gray-800"
                                bubble-class="w-48 px-3" edge-aware :text="__('vault_definition')" />
            </div>

            <div class="relative">
                <select id="vault_id"
                        name="vault_id"
                        class="mt-1 block w-full border-gray-300 rounded-md shadow-xs {{ $settingsLocked || $vaultLockedByShare ? 'cursor-not-allowed opacity-60' : 'cursor-pointer' }}"
                        @disabled($settingsLocked || $vaultLockedByShare)>
                    <option value="">{{ __('No vault selected') }}</option>
                    @foreach($userVaults as $vault)
                        <option value="{{ $vault->id }}" {{ old('vault_id', $piggyBank->vault_id) == $vault->id ? 'selected' : '' }}>
                            {{ $vault->name }}
                        </option>
                    @endforeach
                </select>
                @if($settingsLocked)
                    <div @click="showVaultWarning = true; setTimeout(() => { showVaultWarning = false }, 5000);"
                         class="absolute inset-0 z-10 cursor-not-allowed"
                         style="background: transparent"></div>
                @endif
            </div>

            @if($vaultLockedByShare)
                <p class="mt-2 flex items-start gap-1 text-sm text-gray-600" data-vault-locked-by-share>
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="mt-0.5 size-4 shrink-0" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
                    </svg>
                    <span>{{ __('share_vault_locked') }}</span>
                </p>
            @elseif($userVaults->count() === 0)
                <div class="mt-2">
                    <a href="{{ localizedRoute('localized.vaults.create') }}"
                       class="text-blue-600 hover:text-blue-700 underline text-sm">
                        {{ __('Create Vault') }}
                    </a>
                </div>
            @endif

            <x-input-error :messages="$errors->get('vault_id')" class="mt-2" />

            <template x-if="showVaultWarning && isStatusDisabled">
                <div class="mt-2 text-sm text-red-600 flex items-center">
                    <svg class="w-4 h-4 mr-1 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                        <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd" />
                    </svg>
                    {{ __('vault_cant_connect_status', ['status' => strtolower(__($piggyBank->status))]) }}
                </div>
            </template>
        </div>
        @endif

        <p x-show="reminderMissing !== null" x-cloak x-text="missingMessages[reminderMissing]" class="text-sm text-gray-500"></p>

        <div class="flex flex-col items-center gap-3 sm:flex-row sm:justify-end">
            <x-secondary-button type="button"
                                @click="$refs.settingsForm.reset(); hasTargetDate = !! $refs.targetDateInput?.value; editing = false"
                                class="w-[200px] sm:w-auto justify-center">
                {{ __('Cancel') }}
            </x-secondary-button>
            <x-primary-button type="submit" x-bind:disabled="reminderMissing !== null" class="w-[200px] sm:w-auto justify-center disabled:opacity-25">
                {{ __('Save') }}
            </x-primary-button>
        </div>
    </form>
</section>

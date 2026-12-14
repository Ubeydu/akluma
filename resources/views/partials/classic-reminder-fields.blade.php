{{--
    The classic savings reminder fields (#680), shared by the classic create form and the
    settings form. The switch reveals the amount, the rhythm and the day for that rhythm.
    Switching off only hides the fields, so their values are submitted and kept, and
    switching on again restores them. Field names match PiggyBank::classicReminderValidation().

    $reminder: the initial values (enabled, amount, frequency, weekday, day_of_month)
    $currency: the piggy bank's currency (on the create form, the one the select starts on),
        for the amount field's decimals and the code beside it
    $heading: the text above the switch; $headingClass its classes
    $showProjection: true on the create form, where the balance is zero, to show how long the
        rule takes to reach the target ("Reach €500 in about 10 weeks."). The settings card
        leaves it off, since it would have to count from what is already saved.
    $disabled: true on a done or cancelled piggy bank

    The partial dispatches reminder-missing on the window with missing set to 'both', 'amount',
    'day', 'over_target' (the amount is more than the form's classic_target field) or null
    (switched off, or complete), so the page can disable its submit buttons and say what is
    wrong beside them. The dispatch waits a tick so
    listeners further down the page exist on the first render. A field's error message hides
    as soon as the saver changes that field. Resetting the surrounding form (the settings
    Cancel button) puts the fields back to their first values. A deposit that reaches the
    target dispatches classic-reminder-switched-off, which switches the form off to match.
--}}
@php
    $disabled ??= false;
    $showProjection ??= false;
    $firstReminderDates = app(\App\Services\ClassicReminderService::class)->firstReminderDateLabels();
    $reminderFieldClass = 'border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-xs mt-1 block w-full'.($disabled ? ' cursor-not-allowed opacity-60' : '');
    $reminderHasDecimals = \App\Helpers\CurrencyHelper::hasDecimalPlaces($currency);
@endphp

<div x-data="{
        reminderOn: @js((bool) $reminder['enabled']),
        amount: @js((string) ($reminder['amount'] ?? '')),
        frequency: @js($reminder['frequency'] ?: 'weeks'),
        weekday: @js((string) ($reminder['weekday'] ?? '')),
        dayOfMonth: @js((string) ($reminder['day_of_month'] ?? '')),
        target: '',
        currency: @js($currency),
        projectionTemplates: @js($showProjection ? [
            'weeks_one' => __('classic_reminder_projection_weeks_one'),
            'weeks_many' => __('classic_reminder_projection_weeks_many'),
            'months_one' => __('classic_reminder_projection_months_one'),
            'months_many' => __('classic_reminder_projection_months_many'),
        ] : null),
        get projection() {
            const target = Number(this.target);
            const amount = Number(this.amount);
            if (!this.projectionTemplates || this.reminderMissing !== null || !(target > 0) || !(amount > 0)) return null;
            const count = Math.ceil(target / amount);
            const money = new Intl.NumberFormat(document.documentElement.lang, {
                style: 'currency',
                currency: this.currency,
                maximumFractionDigits: Number.isInteger(target) ? 0 : 2,
            }).format(target);
            return this.projectionTemplates[this.frequency + (count === 1 ? '_one' : '_many')]
                .replace(':count', count)
                .replace(':target', money);
        },
        firstDates: @js($firstReminderDates),
        touched: {},
        initial: {},
        get reminderMissing() {
            if (!this.reminderOn) return null;
            const noAmount = this.amount.trim() === '';
            const noDay = (this.frequency === 'weeks' ? this.weekday : this.dayOfMonth) === '';
            if (noAmount || noDay) return noAmount && noDay ? 'both' : (noAmount ? 'amount' : 'day');
            const overTarget = this.target.trim() !== '' && Number(this.amount) > Number(this.target);
            return overTarget ? 'over_target' : null;
        },
        get firstDate() {
            const day = this.frequency === 'weeks' ? this.weekday : this.dayOfMonth;
            return day ? this.firstDates[this.frequency][day] : null;
        },
    }"
    x-init="
        initial = { reminderOn, amount, frequency, weekday, dayOfMonth };
        const targetInput = $el.closest('form')?.querySelector('#classic_target');
        if (targetInput) {
            target = targetInput.value;
            targetInput.addEventListener('input', () => target = targetInput.value);
        }
        $el.closest('form')?.addEventListener('reset', () => setTimeout(() => { Object.assign($data, initial); touched = {}; if (targetInput) target = targetInput.value; }));
    "
    x-effect="const missing = reminderMissing; setTimeout(() => $dispatch('reminder-missing', { missing }))"
    @currency-changed.window="currency = $event.detail.currency"
    @classic-reminder-switched-off.window="reminderOn = false; initial.reminderOn = false">
    <p class="{{ $headingClass }}">{{ $heading }}</p>

    <x-toggle-switch name="classic_reminder_enabled" model="reminderOn" :label="__('classic_reminder_switch')" :disabled="$disabled" class="mt-3 max-w-md" />

    <div x-show="reminderOn" x-cloak class="mt-4 space-y-4 border-l-2 border-indigo-100 pl-4">
        <div>
            <x-input-label for="classic_reminder_amount" :value="__('classic_reminder_amount_label')" />
            <div class="mt-1 flex items-center gap-2">
                <x-amount-input id="classic_reminder_amount" name="classic_reminder_amount"
                                class="block w-full sm:w-48"
                                :has-decimals="$reminderHasDecimals"
                                :disabled="$disabled"
                                x-model="amount"
                                x-on:input="touched.amount = true" />
                <span class="text-sm text-gray-500" data-currency-code>{{ $currency }}</span>
            </div>
            {{-- What Akluma understood, in the page's format; resources/js/amount-input.js fills it (#1139) --}}
            <p data-amount-echo-for="classic_reminder_amount" data-currency="{{ $currency }}" class="mt-1 hidden text-base font-semibold text-blue-900" aria-live="polite"></p>
            <x-input-error x-show="!touched.amount" :messages="$errors->get('classic_reminder_amount')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="classic_reminder_frequency" :value="__('classic_reminder_frequency_label')" />
            <select id="classic_reminder_frequency" name="classic_reminder_frequency" x-model="frequency" @change="touched.frequency = true"
                    class="{{ $reminderFieldClass }} cursor-pointer" @disabled($disabled)>
                <option value="weeks">{{ __('classic_reminder_every_week') }}</option>
                <option value="months">{{ __('classic_reminder_every_month') }}</option>
            </select>
            <x-input-error x-show="!touched.frequency" :messages="$errors->get('classic_reminder_frequency')" class="mt-2" />
        </div>

        <div x-show="frequency === 'weeks'">
            <x-input-label for="classic_reminder_weekday" :value="__('classic_reminder_day_label')" />
            <select id="classic_reminder_weekday" name="classic_reminder_weekday" x-model="weekday" @change="touched.weekday = true"
                    class="{{ $reminderFieldClass }} cursor-pointer" @disabled($disabled)>
                <option value="">{{ __('classic_reminder_choose_day') }}</option>
                @foreach(app(\App\Services\SavingDayService::class)->weekdayNames() as $isoWeekday => $weekdayName)
                    <option value="{{ $isoWeekday }}">{{ $weekdayName }}</option>
                @endforeach
            </select>
            <x-input-error x-show="!touched.weekday" :messages="$errors->get('classic_reminder_weekday')" class="mt-2" />
        </div>

        <div x-show="frequency === 'months'">
            <x-input-label for="classic_reminder_day_of_month" :value="__('classic_reminder_day_label')" />
            <select id="classic_reminder_day_of_month" name="classic_reminder_day_of_month" x-model="dayOfMonth" @change="touched.dayOfMonth = true"
                    class="{{ $reminderFieldClass }} cursor-pointer" @disabled($disabled)>
                <option value="">{{ __('classic_reminder_choose_day') }}</option>
                @foreach(range(1, 31) as $day)
                    <option value="{{ $day }}">{{ $day === 31 ? __('day_31_option') : $day }}</option>
                @endforeach
            </select>
            <x-input-error x-show="!touched.dayOfMonth" :messages="$errors->get('classic_reminder_day_of_month')" class="mt-2" />
        </div>

        <div class="space-y-1 text-xs text-gray-500">
            <p x-show="firstDate" x-text="@js(__('classic_reminder_first_on', ['date' => '__DATE__'])).replace('__DATE__', firstDate)"></p>
            <p x-show="frequency === 'months' && Number(dayOfMonth) >= 29">{{ __('classic_reminder_short_months') }}</p>
            <p x-show="projection" x-text="projection"></p>
            <p x-show="target.trim() !== ''">{{ __('classic_reminder_stops_at_target') }}</p>
        </div>
    </div>
</div>

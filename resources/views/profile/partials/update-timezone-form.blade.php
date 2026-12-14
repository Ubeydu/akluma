{{--
    The account's time zone (#495). Picking a zone only fills the picker: the change waits
    for Save, because it moves every reminder and every date the user sees. Cancel puts the
    saved zone back. When this device reports a zone with a different clock from the saved
    one, a hint names it with a button that fills the picker. The behaviour is timezoneCard
    in resources/js/timezone-picker.js. The confirmation after a save sits at the top of the
    page, in profile.partials.timezone-updated-status.
--}}
@php
    $savedTimezone = \App\Helpers\TimezoneHelper::pickerOption(auth()->user()->timezone ?: 'UTC');
@endphp

<section
    x-data="timezoneCard(@js([
        'saved' => $savedTimezone,
        'hiddenFor' => auth()->user()->timezone_hint_hidden_for,
        'labels' => [
            'differs' => __('timezone_device_differs'),
            'use' => __('timezone_device_use'),
            'now' => __('timezone_now_there'),
        ],
    ]))"
    @timezone-picked="selected = $event.detail"
    @timezone-device="device = $event.detail"
>
    <header>
        <h2 class="text-lg font-medium text-gray-900">
            {{ __('timezone_section_title') }}
        </h2>

        <p class="mt-1 text-sm text-gray-600">
            {{ __('timezone_section_description') }}
        </p>
    </header>

    <form method="post" action="{{ route('localized.update-timezone', ['locale' => app()->getLocale()]) }}" class="mt-6">
        @csrf

        <x-input-label for="profile_timezone" :value="__('timezone_field_label')" />
        <x-timezone-picker id="profile_timezone" class="mt-1 w-full sm:w-80" :selected="$savedTimezone['id']" />
        <x-input-error :messages="$errors->get('timezone')" class="mt-2" />

        <p class="mt-2 text-sm text-gray-600" x-text="nowLine">
            {{ __('timezone_now_there', ['time' => $savedTimezone['time']]) }}
        </p>

        <div x-show="mismatch" x-cloak class="mt-4 flex flex-col items-start gap-3 rounded-md bg-indigo-50 p-3">
            <p class="text-sm text-indigo-900" x-text="mismatch ? deviceLine : ''"></p>
            <x-secondary-button x-show="mismatch && selected.id !== device.id" @click="useDevice()"><span x-text="mismatch ? useLabel : ''"></span></x-secondary-button>
            <div x-show="hiddenOnPiggyBanks" class="flex w-full flex-wrap items-center gap-x-2 border-t border-indigo-200 pt-2 text-sm text-indigo-900">
                <span>{{ __('timezone_hint_hidden_on_piggy_banks') }}</span>
                <button type="submit" form="timezone-hint-show" class="min-h-11 font-semibold underline cursor-pointer hover:text-indigo-700">{{ __('timezone_hint_show_again') }}</button>
            </div>
        </div>

        <p x-show="dirty" x-cloak class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            {{ __('timezone_not_saved', ['zone' => $savedTimezone['city'].' ('.$savedTimezone['offset'].')']) }}
        </p>

        <div class="mt-6 flex flex-wrap items-center gap-3">
            <x-primary-button x-bind:disabled="! dirty" class="disabled:opacity-50">{{ __('Save') }}</x-primary-button>
            <x-secondary-button x-show="dirty" x-cloak @click="reset()">{{ __('Cancel') }}</x-secondary-button>
        </div>
    </form>

    <form id="timezone-hint-show" method="post" action="{{ route('localized.timezone-hint.show', ['locale' => app()->getLocale()]) }}" class="hidden">
        @csrf
    </form>
</section>

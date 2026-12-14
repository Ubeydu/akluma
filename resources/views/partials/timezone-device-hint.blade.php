{{--
    The device time zone hint in the Piggy bank settings card (#495). It renders only where a
    reminder can go out: an active scheduled piggy bank, or an active classic one with its
    reminder on. timezoneDeviceHint (resources/js/timezone-match.js) then shows it only when
    this device's zone keeps a different clock from the account's and the user has not hidden
    that device zone. Changing the zone happens on the Profile page, never here.
--}}
@php
    $user = auth()->user();
    $hintApplies = $piggyBank->status === 'active'
        && (! $piggyBank->isClassic() || $piggyBank->classic_reminder_enabled);
    $savedTimezone = \App\Helpers\TimezoneHelper::pickerOption($user->timezone ?: 'UTC');
    $profileUrl = localizedRoute('localized.profile.edit').'#timezone';
@endphp

@if ($hintApplies)
    <div
        x-data="timezoneDeviceHint(@js([
            'saved' => $savedTimezone['id'],
            'hiddenFor' => $user->timezone_hint_hidden_for,
            'hideUrl' => route('localized.timezone-hint.hide', ['locale' => app()->getLocale()]),
            'labels' => [
                'line' => __('timezone_hint_line', ['zone' => $savedTimezone['city'].' ('.$savedTimezone['offset'].')']),
            ],
        ]))"
        x-show="visible"
        x-cloak
        data-timezone-device-hint
    >
        <div x-show="! hidden" class="mt-5 flex items-start gap-2.5 rounded-md bg-indigo-50 p-3">
            <svg class="mt-0.5 h-5 w-5 shrink-0 text-indigo-700" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                <circle cx="12" cy="12" r="9"/>
                <path d="M12 7v5l3 2"/>
            </svg>
            <div class="flex flex-col items-start gap-1 text-sm text-indigo-900">
                <p x-text="line"></p>
                <a href="{{ $profileUrl }}" class="font-semibold underline hover:text-indigo-700">{{ __('timezone_hint_change_link') }}</a>
                <button type="button" @click="hide()" class="min-h-11 font-semibold underline cursor-pointer hover:text-indigo-700">{{ __('timezone_hint_hide') }}</button>
                <p x-show="failed" x-cloak class="text-red-700">{{ __('timezone_hint_hide_failed') }}</p>
            </div>
        </div>

        <div x-show="hidden" x-cloak role="status" class="mt-5 rounded-md border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700">
            <a href="{{ $profileUrl }}" class="underline hover:text-gray-900">{{ __('timezone_hint_hidden') }}</a>
        </div>
    </div>
@endif

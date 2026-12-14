<x-guest-layout>
    @php
        $setting = __('Receive notifications via email');
        $profileUrl = localizedRoute('localized.profile.edit');
    @endphp

    @if ($state === 'on')
        <h1 class="text-lg font-semibold text-gray-900">{{ __('reminder_emails_stop_title') }}</h1>

        <p class="mt-3 text-[15px] leading-[22px] text-gray-600">
            {{ __('reminder_emails_stop_intro', ['email' => $user->email]) }}
        </p>

        <form method="POST" action="{{ URL::signedRoute('reminder-emails.stop.confirm', ['user' => $user->id]) }}" class="mt-5 flex flex-col gap-4">
            @csrf
            <x-auth.button>{{ __('reminder_emails_stop_button') }}</x-auth.button>
        </form>

        <p class="mt-4 text-sm text-gray-500">{{ __('reminder_emails_stop_other_emails') }}</p>
    @elseif ($state === 'off')
        <h1 class="text-lg font-semibold text-gray-900">{{ __('reminder_emails_off_title') }}</h1>

        <p class="mt-3 text-[15px] leading-[22px] text-gray-600">
            {{ __('reminder_emails_off_message', ['setting' => $setting]) }}
        </p>

        <a href="{{ $profileUrl }}" class="mt-4 inline-block text-sm font-medium text-blue-600 underline hover:text-blue-800">
            {{ __('reminder_emails_profile_link') }}
        </a>
    @else
        <h1 class="text-lg font-semibold text-gray-900">{{ __('reminder_emails_link_broken_title') }}</h1>

        <p class="mt-3 text-[15px] leading-[22px] text-gray-600">
            {{ __('reminder_emails_link_broken_message', ['setting' => $setting]) }}
        </p>

        <a href="{{ $profileUrl }}" class="mt-4 inline-block text-sm font-medium text-blue-600 underline hover:text-blue-800">
            {{ __('reminder_emails_profile_link') }}
        </a>
    @endif
</x-guest-layout>

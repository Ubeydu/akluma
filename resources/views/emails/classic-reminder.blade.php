<x-mail::message>
# {{ __('classic_reminder_email_title') }}

{{ __('saving_reminder_greeting', ['name' => $user->name]) }}

{{ __('classic_reminder_email_message', ['amount' => $formattedAmount, 'piggy_bank_name' => $piggyBank->name]) }}

<x-mail::button :url="$addUrl">
{{ __('classic_reminder_email_saved_button') }}
</x-mail::button>

{{ __('classic_reminder_email_saved_explainer', ['amount' => $formattedAmount]) }}

[{{ __('view_piggy_bank') }}]({{ $piggyBankUrl }})

{{ $rhythm }}

{{ __('saving_reminder_closing') }}<br>
{{ config('app.name') }}

<x-slot:subcopy>
[{{ __('reminder_emails_stop_title') }}]({{ $stopRemindersUrl }})
</x-slot:subcopy>
</x-mail::message>

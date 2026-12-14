<x-mail::message>
# {{ __('classic_reminder_paused_email_title') }}

{{ __('saving_reminder_greeting', ['name' => $user->name]) }}

{{ __('classic_reminder_paused_email_message', ['count' => $reminderCount, 'piggy_bank_name' => $piggyBankName]) }}

<x-mail::button :url="$piggyBankUrl">
{{ __('view_piggy_bank') }}
</x-mail::button>

{{ __('classic_reminder_paused_email_switch_on', ['setting' => __('classic_reminder_edit_label')]) }}

{{ __('saving_reminder_closing') }}<br>
{{ config('app.name') }}

<x-slot:subcopy>
[{{ __('reminder_emails_stop_title') }}]({{ $stopRemindersUrl }})
</x-slot:subcopy>
</x-mail::message>

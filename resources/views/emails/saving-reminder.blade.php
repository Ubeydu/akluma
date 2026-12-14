<x-mail::message>
# {{ __('saving_reminder_title') }}

{{ __('saving_reminder_greeting', ['name' => $user->name]) }}

{{ __('saving_reminder_message', [
'amount' => $formattedAmount,
'piggy_bank_name' => $piggyBank->name,
'date' => $formattedDate,
]) }}

<x-mail::button :url="$piggyBankUrl">
{{ __('view_piggy_bank') }}
</x-mail::button>

{{ __('saving_reminder_additional_message', [
'button' => __('manual_add_money_button'),
'schedule' => __('Saving Schedule'),
]) }}

{{ __('saving_reminder_closing') }}
{{ config('app.name') }}

<x-slot:subcopy>
[{{ __('reminder_emails_stop_title') }}]({{ $stopRemindersUrl }})
</x-slot:subcopy>
</x-mail::message>

<x-mail::message>
# {{ __('premium_gift_email_title') }}

{{ __('saving_reminder_greeting', ['name' => $user->name]) }}

{{ $endDate ? __('premium_gift_email_message', ['date' => $endDate]) : __('premium_gift_email_message_no_end') }}

{{ __('premium_includes') }}

@foreach($featureLines as $line)
- {{ $line }}
@endforeach

@if($endDate)
{{ __('premium_gift_email_after_end') }}
@endif

<x-mail::button :url="$statisticsUrl">
{{ __('premium_gift_email_button') }}
</x-mail::button>

{{ __('saving_reminder_closing') }}<br>
{{ config('app.name') }}
</x-mail::message>

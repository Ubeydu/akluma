<x-mail::message>
<x-slot:preheader>
{{ __('login_code_preheader', ['minutes' => $minutes]) }}
</x-slot:preheader>

# {{ __('login_code_title') }}

{{ __('login_code_intro') }}

<x-mail::panel>
<p style="margin: 0; text-align: center; font-size: 32px; font-weight: bold; letter-spacing: 8px; padding-left: 8px; color: #1f2142;">{{ $code }}</p>
</x-mail::panel>

<x-mail::button :url="$openUrl">
{{ __('login_code_button') }}
</x-mail::button>

{{ __('login_code_expiry', ['minutes' => $minutes]) }}

{{ __('login_code_ignore') }}

{{ __('Regards,') }}<br>
{{ config('app.name') }}
</x-mail::message>

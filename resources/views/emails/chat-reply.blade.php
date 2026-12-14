<x-mail::message>
# {{ __('chat.email_title') }}

{{ __('chat.email_intro') }}

@foreach ($replies as $reply)
<x-mail::panel>
@if ($reply->body !== '')
{{ $reply->body }}

@endif
@if ($reply->images->isNotEmpty())
*{{ trans_choice('chat.email_images', $reply->images->count()) }}*
@endif
</x-mail::panel>
@endforeach

<x-mail::button :url="$chatUrl">
{{ __('chat.email_button') }}
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>

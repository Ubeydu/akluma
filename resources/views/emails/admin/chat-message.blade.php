@component('mail::message')
# {{ $conversation->displayName() }} wrote in the chat

{{ $conversation->isGuest() ? 'Guest' : 'User' }} · writes in {{ $languageName }}

@component('mail::panel')
@if ($chatMessage->body !== '')
{{ $chatMessage->body }}

@endif
@if ($chatMessage->images->isNotEmpty())
*{{ $chatMessage->images->count() }} {{ str('picture')->plural($chatMessage->images->count()) }} in the chat*
@endif
@endcomponent

More messages in this conversation will not send another email until you read it.

@component('mail::button', ['url' => $inboxUrl])
Open in the inbox
@endcomponent
@endcomponent

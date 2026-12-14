{{--
    The invite page for a signed-out visitor (#576). A chat app's preview robot sees this
    page too, so its preview tags name the owner and nothing else: never the piggy bank.
--}}
@section('title', __('join_page_title').' - '.__('app_name'))
@section('og_title', __('join_og_title', ['owner' => $owner->name]))
@section('og_description', __('join_og_description'))
@section('twitter_title', __('join_og_title', ['owner' => $owner->name]))
@section('twitter_description', __('join_og_description'))

<x-guest-layout>
    @if($refusal)
        @include('partials.join-refusal')
    @else
        <h1 class="text-2xl font-semibold text-akluma-navy">{{ __('join_guest_title') }}</h1>
        <p class="mt-2 text-base text-gray-700">{{ __('join_invited_by', ['owner' => $owner->name]) }}</p>

        <div class="mt-4">
            @include('partials.join-piggy-bank-box')
        </div>

        <p class="mt-4 text-sm text-gray-700">{{ __('join_guest_prompt') }}</p>

        <div class="mt-4 flex flex-col gap-3">
            <a href="{{ localizedRoute('localized.register') }}"
               class="flex h-12 items-center justify-center rounded-xl bg-indigo-600 px-4 text-base font-semibold text-white hover:bg-indigo-700">
                {{ __('join_create_account') }}
            </a>
            <a href="{{ localizedRoute('localized.login') }}"
               class="flex h-12 items-center justify-center rounded-xl border border-gray-300 bg-white px-4 text-base font-semibold text-akluma-navy hover:bg-gray-50">
                {{ __('join_log_in') }}
            </a>
        </div>

        <p class="mt-4 text-xs text-gray-500">
            {{ __('join_valid_until', ['date' => $invite->expires_at->timezone(config('app.timezone'))->translatedFormat('d F Y')]) }}
        </p>
    @endif

    @include('partials.join-clean-address')
</x-guest-layout>

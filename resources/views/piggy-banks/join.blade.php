{{-- The invite page for a signed-in visitor (#576): what joining means, the name the others will see, and Join. --}}
@section('title', __('join_page_title').' - '.__('app_name'))

<x-app-layout>
    <x-slot name="header">
        <h1 class="font-semibold text-xl text-gray-900 leading-tight">{{ __('join_page_title') }}</h1>
    </x-slot>

    <div class="py-4 px-4">
        <div class="max-w-xl mx-auto">
            <div class="bg-white overflow-hidden shadow-xs rounded-lg">
                <div class="p-5 sm:p-6">
                    @if($refusal)
                        @include('partials.join-refusal')
                    @else
                        <p class="text-base text-gray-700">{{ __('join_invited_by', ['owner' => $owner->name]) }}</p>

                        <div class="mt-4">
                            @include('partials.join-piggy-bank-box')
                        </div>

                        <h2 class="mt-6 text-sm font-semibold text-gray-900">{{ __('join_can_heading') }}</h2>
                        <ul class="mt-2 flex flex-col gap-2 text-sm text-gray-700">
                            @foreach(['join_can_money', 'join_can_edit', 'join_can_see', 'join_can_leave'] as $canKey)
                                <li class="flex items-start gap-2">
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="mt-0.5 size-4 shrink-0 text-green-700" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                                    </svg>
                                    <span>{{ __($canKey) }}</span>
                                </li>
                            @endforeach
                        </ul>

                        <form method="POST" action="{{ localizedRoute('localized.join.accept') }}" class="mt-6">
                            @csrf

                            <x-input-label for="name" :value="__('join_name_label')" />
                            <x-text-input id="name" name="name" type="text" class="mt-1 block w-full"
                                          :value="old('name', auth()->user()->name)" required maxlength="255" autocomplete="name" />
                            <p class="mt-1 text-xs text-gray-500">{{ __('join_name_hint') }}</p>
                            <x-input-error :messages="$errors->get('name')" class="mt-2" />

                            <div class="mt-6 flex flex-col items-center gap-3">
                                <x-primary-button class="w-full justify-center min-h-11">
                                    {{ __('join_button', ['name' => $piggyBank->name]) }}
                                </x-primary-button>
                                <a href="{{ localizedRoute('localized.dashboard') }}" class="min-h-11 inline-flex items-center text-sm font-medium text-gray-600 underline hover:text-gray-800">
                                    {{ __('join_not_now') }}
                                </a>
                            </div>
                        </form>

                        <p class="mt-2 text-center text-xs text-gray-500">
                            {{ __('join_valid_until', ['date' => $invite->expires_at->timezone(auth()->user()->timezone ?: config('app.timezone'))->translatedFormat('d F Y')]) }}
                        </p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    @include('partials.join-clean-address')
</x-app-layout>

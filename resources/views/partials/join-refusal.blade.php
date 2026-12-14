{{--
    Why an invite link cannot take this person (#576), one of SharedPiggyBankService's
    REFUSED_* reasons. Owner and member get a way into the piggy bank; a signed-in user
    otherwise gets their piggy banks.
--}}
@php
    $refusalParams = [
        'name' => $piggyBank->name,
        'owner' => $owner->name,
        'max' => \App\Models\PiggyBank::MAX_MEMBERS,
        'date' => $memberSince?->timezone(auth()->user()?->timezone ?: config('app.timezone'))->translatedFormat('d F Y'),
    ];
    $opensPiggyBank = in_array($refusal, [\App\Services\SharedPiggyBankService::REFUSED_OWNER, \App\Services\SharedPiggyBankService::REFUSED_MEMBER], true);
@endphp
<div data-join-refusal="{{ $refusal }}">
    <h1 class="text-lg font-semibold text-gray-900">{{ __('join_refused_'.$refusal.'_title', $refusalParams) }}</h1>
    <p class="mt-2 text-sm text-gray-700">{{ __('join_refused_'.$refusal.'_text', $refusalParams) }}</p>

    @auth
        <div class="mt-4">
            @if($opensPiggyBank)
                <a href="{{ localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]) }}"
                   class="inline-flex min-h-11 items-center justify-center rounded-md bg-blue-600 px-4 font-medium text-white hover:bg-blue-700">
                    {{ __('join_open_piggy_bank', ['name' => $piggyBank->name]) }}
                </a>
            @else
                <a href="{{ localizedRoute('localized.piggy-banks.index') }}"
                   class="inline-flex min-h-11 items-center justify-center rounded-md bg-blue-600 px-4 font-medium text-white hover:bg-blue-700">
                    {{ __('join_go_to_piggy_banks') }}
                </a>
            @endif
        </div>
    @endauth
</div>

{{--
    Email step of the code sign-in (#592). Clicking the button under the consent line is the
    agreement, recorded through the two hidden fields. Pass $steps to show the numbered
    sign-up steps instead of $instruction, and $withName for the optional name field.
--}}
<form method="POST" action="{{ localizedRoute('localized.email-code.store') }}" class="flex flex-col gap-3">
    @csrf

    @if (! empty($steps))
        <ol class="flex flex-col gap-2 text-[15px] leading-[22px] text-gray-600">
            @foreach ($steps as $step)
                <li class="flex items-start gap-2.5">
                    <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-[13px] font-semibold text-indigo-600">{{ $loop->iteration }}</span>
                    <span>{{ $step }}</span>
                </li>
            @endforeach
        </ol>
    @else
        <p class="text-[15px] leading-[22px] text-gray-600">{{ $instruction }}</p>
    @endif

    @if (! empty($withName))
        <div class="mt-1">
            <x-auth.label for="code-name" :value="__('name_optional')" />
            <x-auth.input id="code-name" class="mt-1.5" type="text" name="name" :value="old('name')" autocomplete="name" maxlength="255" />
            <x-auth.input-error :messages="$errors->emailCode->get('name')" class="mt-2" />
        </div>
    @endif

    <div>
        <x-auth.label for="code-email" :value="__('Email')" />
        <x-auth.input id="code-email" class="mt-1.5" type="email" name="email" :value="old('email', request('email'))" required autocomplete="username" />
        <x-auth.input-error :messages="$errors->emailCode->get('email')" class="mt-2" />
        <x-auth.input-error :messages="array_merge($errors->emailCode->get('terms'), $errors->emailCode->get('privacy'))" class="mt-2" />
    </div>

    <input type="hidden" name="terms" value="1">
    <input type="hidden" name="privacy" value="1">

    <x-auth.button>
        {{ __('email_code_button') }}
    </x-auth.button>
</form>

@include('auth.partials.consent-line')

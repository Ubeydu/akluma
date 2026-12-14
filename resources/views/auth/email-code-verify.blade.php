@section('title', __('email_code_verify_title') . ' - ' . __('app_name'))

<x-guest-layout>
    <x-auth-session-status class="mb-4 text-green-700" :status="session('status')" />

    <div class="flex h-14 w-14 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-600">
        <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2.5"/><path d="M3.5 7l8.5 6 8.5-6"/></svg>
    </div>

    <h1 class="mt-5 text-2xl font-semibold text-akluma-navy">{{ __('email_code_verify_title') }}</h1>
    <p class="mt-1.5 text-[15px] leading-[22px] text-gray-600">
        {{ __('email_code_sent_to', ['email' => $email]) }}
        {{ __('login_code_expiry', ['minutes' => \App\Services\LoginCodeService::CODE_LIFETIME_MINUTES]) }}
    </p>

    {{--
        One real input carries the code; the six boxes only draw it. Keyboards, autofill and
        paste all act on the input, and anything that is not a digit is dropped. The form
        sends itself on the sixth digit. Consent and timezone travel with this form, because
        the email's link can open this screen in a browser that never saw the email step.
    --}}
    <form
        method="POST"
        action="{{ localizedRoute('localized.email-code.verify') }}"
        class="mt-5 flex flex-col gap-4"
        x-data="{
            digits: '',
            focused: false,
            hasError: @js($errors->has('code')),
            submitted: false,
            init() {
                // autofocus runs before Alpine starts, so the first focus event is missed
                this.focused = document.activeElement === this.$refs.code;
            },
            update(event) {
                this.digits = event.target.value.replace(/\D/g, '').slice(0, 6);
                event.target.value = this.digits;
                this.hasError = false;
                if (this.digits.length === 6 && ! this.submitted) {
                    this.submitted = true;
                    this.$nextTick(() => this.$root.requestSubmit());
                }
            },
        }"
    >
        @csrf

        <div>
            <x-auth.label for="code" :value="__('email_code_label')" />

            <div class="relative mt-1.5">
                <input
                    id="code"
                    name="code"
                    type="text"
                    inputmode="numeric"
                    autocomplete="one-time-code"
                    required
                    autofocus
                    aria-describedby="code-help"
                    x-on:input="update($event)"
                    x-ref="code"
                    x-on:focus="focused = true"
                    x-on:click="focused = true"
                    x-on:blur="focused = false"
                    class="absolute inset-0 z-10 h-full w-full cursor-text border-0 bg-transparent p-0 text-base text-transparent caret-transparent selection:bg-transparent focus:ring-0 focus:outline-hidden"
                >
                <div class="flex items-center justify-between gap-1.5" aria-hidden="true">
                    @foreach ([0, 1, 2, 'gap', 3, 4, 5] as $index)
                        @if ($index === 'gap')
                            <div class="h-0.5 w-2.5 shrink-0 rounded-full bg-indigo-200"></div>
                        @else
                            <div
                                class="flex h-14 min-w-0 flex-1 items-center justify-center rounded-xl border text-[26px] font-semibold text-akluma-navy tabular-nums"
                                x-bind:class="hasError
                                    ? 'border-red-600 bg-red-50'
                                    : (focused && digits.length === {{ $index }}
                                        ? 'border-indigo-600 bg-white ring-4 ring-indigo-600/15'
                                        : (digits.length > {{ $index }} ? 'border-gray-300 bg-gray-50' : 'border-gray-300 bg-white'))"
                            >
                                <span x-text="digits[{{ $index }}] ?? ''"></span>
                                <span x-show="focused && digits.length === {{ $index }}" x-cloak class="h-6.5 w-0.5 animate-pulse bg-indigo-600"></span>
                            </div>
                        @endif
                    @endforeach
                </div>
            </div>

            @error('code')
                <p x-show="hasError" class="mt-2 flex items-center gap-1.5 text-sm font-medium text-red-700">
                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5"/><path d="M12 16h.01"/></svg>
                    {{ $message }}
                </p>
            @enderror
        </div>

        <input type="hidden" name="terms" value="1">
        <input type="hidden" name="privacy" value="1">
        <input type="hidden" id="code-timezone" name="timezone" value="">
        <script>
            document.getElementById('code-timezone').value = Intl.DateTimeFormat().resolvedOptions().timeZone;
        </script>

        <x-auth.button x-bind:disabled="digits.length < 6">
            {{ __('email_code_submit') }}
        </x-auth.button>
    </form>

    @include('auth.partials.consent-line')

    {{--
        Help for someone whose code has not arrived. The wait before a new code lives here,
        next to "Did not get the code?", so it reads as the next step for that person and
        not as a timer for everyone. The countdown starts from the server's own value.
    --}}
    <div
        id="code-help"
        class="mt-5 flex items-start gap-2.5 rounded-xl bg-indigo-50/60 px-3.5 py-3"
        x-data="{
            seconds: {{ (int) $secondsUntilResend }},
            init() {
                const timer = setInterval(() => {
                    if (this.seconds <= 0) { clearInterval(timer); return; }
                    this.seconds--;
                }, 1000);
            },
            get waitLine() {
                const time = Math.floor(this.seconds / 60) + ':' + String(this.seconds % 60).padStart(2, '0');
                return @js(__('email_code_resend_in', ['time' => '__TIME__'])).replace('__TIME__', time);
            },
        }"
    >
        <svg class="mt-0.5 h-4.5 w-4.5 shrink-0 text-gray-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5"/><path d="M12 16h.01"/></svg>
        <div class="text-sm leading-5 text-gray-700">
            <p class="hidden pointer-coarse:block mb-1">{{ __('email_code_notification_hint') }}</p>
            <p>{{ __('email_code_spam') }}</p>
            <p x-show="seconds > 0" x-text="waitLine" class="mt-1"></p>
            <form method="POST" action="{{ localizedRoute('localized.email-code.resend') }}" x-show="seconds <= 0" x-cloak class="mt-2.5">
                @csrf
                <button type="submit" class="flex h-9 items-center gap-1.5 rounded-full border-[1.5px] border-indigo-600 bg-white px-3.5 text-sm font-semibold text-indigo-600 hover:bg-indigo-50 transition-colors cursor-pointer">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 0 1 15.5-6.2L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-15.5 6.2L3 16"/><path d="M3 21v-5h5"/></svg>
                    {{ __('email_code_resend') }}
                </button>
            </form>
        </div>
    </div>

    @if ($errors->has('email') || $errors->emailCode->has('email'))
        <div class="mt-4 rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700">
            {{ $errors->first('email') ?: $errors->emailCode->first('email') }}
        </div>
    @endif

    <div class="mt-5 flex justify-end">
        <a href="{{ localizedRoute('localized.email-code.change') }}" class="text-sm font-semibold text-gray-700 underline hover:text-akluma-navy">
            {{ __('email_code_change') }}
        </a>
    </div>
</x-guest-layout>

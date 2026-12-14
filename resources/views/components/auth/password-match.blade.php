@props(['for', 'confirm'])

{{-- "Passwords match", placed under the confirmation field it describes (#592). Gray until the two fields are equal. --}}
<p
    id="{{ $confirm }}-match"
    x-data="{
        value: '',
        confirmation: '',
        init() {
            const password = document.getElementById(@js($for));
            const confirmation = document.getElementById(@js($confirm));
            password.addEventListener('input', () => this.value = password.value);
            confirmation.addEventListener('input', () => this.confirmation = confirmation.value);
        },
        met() {
            return this.confirmation !== '' && this.confirmation === this.value;
        },
    }"
    class="mt-2 flex items-center gap-1.5 text-[13px]"
    x-bind:class="met() ? 'text-green-700' : 'text-gray-500'"
>
    <x-auth.check-icon test="match" />
    {{ __('password_rule_match') }}
</p>

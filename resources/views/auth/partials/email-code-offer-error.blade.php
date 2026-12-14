{{-- A code request from the email code offer that was refused, such as during the wait between codes, comes back to the password form. --}}
@if ($errors->emailCode->has('email'))
    <div class="mb-4 rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700">
        {{ $errors->emailCode->first('email') }}
    </div>
@endif

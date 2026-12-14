{{-- The form behind the email code offer; place it outside the password form. The consent line shown on the page covers it. --}}
<form id="email-code-offer" method="POST" action="{{ localizedRoute('localized.email-code.store') }}" class="hidden">
    @csrf
    <input type="hidden" name="email" value="{{ $email }}">
    <input type="hidden" name="terms" value="1">
    <input type="hidden" name="privacy" value="1">
</form>

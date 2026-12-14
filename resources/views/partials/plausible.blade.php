{{--
    Plausible, served through akluma.com (#740). Guests only: what users do after signing up
    stays in Akluma's own tables. The one exception is the first page after an account is
    created, which fires the Signup event. The key is pulled even when Plausible is off, so a
    session never carries it to a later page. A page whose address holds a secret, such as an
    invite link (#576), sets the without_analytics request attribute and loads nothing.
--}}
@php($plausibleSignup = session()->pull(\App\Http\Controllers\PlausibleProxyController::SIGNUP_SESSION_KEY, false))
@if (config('services.plausible.enabled') && ! request()->attributes->get('without_analytics', false) && (auth()->guest() || $plausibleSignup))
    <script async src="{{ route('plausible.script', [], false) }}"></script>
    <script>
        window.plausible=window.plausible||function(){(plausible.q=plausible.q||[]).push(arguments)},plausible.init=plausible.init||function(i){plausible.o=i||{}};
        plausible.init({ endpoint: @json(route('plausible.event', [], false)) });
        @if ($plausibleSignup)
            plausible('Signup');
        @endif
    </script>
@endif

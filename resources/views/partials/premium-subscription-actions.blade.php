{{--
    The subscriber buttons (#985), shared by the Pricing page and Profile. Expects $standing
    from PremiumStandingService. Each button posts to PremiumSubscriptionController, which acts
    on the signed-in user's own subscription. The caller wraps this in data-purchase, so the
    Play app shows none of it (#986).
--}}
@php
    $actionCase = $standing['standing'] ?? null;
    $primaryButton = 'min-h-11 w-full cursor-pointer rounded-lg bg-indigo-600 px-4 font-semibold text-white hover:bg-indigo-700';
    $outlineButton = 'min-h-11 w-full cursor-pointer rounded-lg border border-indigo-300 bg-white px-4 font-semibold text-indigo-700 hover:bg-indigo-50';
    $plainButton = 'min-h-11 w-full cursor-pointer rounded-lg border border-gray-300 bg-white px-4 font-semibold text-gray-700 hover:bg-gray-50';
    $linkButton = 'cursor-pointer text-sm font-medium text-indigo-700 underline hover:text-indigo-900';
@endphp

@switch($actionCase)
    @case(\App\Enums\PremiumStanding::Renewing)
        <div class="flex flex-col gap-3" data-subscription-actions="renewing">
            <form method="POST" action="{{ route('subscription.portal') }}" target="_blank" rel="noopener">
                @csrf
                <input type="hidden" name="target" value="payment_method">
                <button type="submit" class="{{ $outlineButton }}">{{ __('subscription.change_card') }}</button>
            </form>
            <form method="POST" action="{{ route('subscription.portal') }}" target="_blank" rel="noopener">
                @csrf
                <input type="hidden" name="target" value="invoices">
                <button type="submit" class="{{ $outlineButton }}">{{ __('subscription.invoices') }}</button>
            </form>
            <form method="POST" action="{{ route('subscription.portal') }}" target="_blank" rel="noopener">
                @csrf
                <input type="hidden" name="target" value="cancel">
                <button type="submit" class="{{ $plainButton }}">{{ __('subscription.cancel') }}</button>
            </form>
        </div>
        @break

    @case(\App\Enums\PremiumStanding::Cancelling)
        {{-- Only while Paddle still accepts the change: not within 30 minutes of the end. --}}
        @if ($standing['can_undo'] ?? false)
            <form method="POST" action="{{ route('subscription.undo-cancellation') }}" data-subscription-actions="cancelling">
                @csrf
                <button type="submit" class="{{ $primaryButton }}">{{ __('subscription.undo') }}</button>
            </form>
            <p class="text-sm text-gray-600">{{ __('subscription.undo_note', ['date' => \App\Services\PremiumStandingService::displayDate($standing['date'], auth()->user())]) }}</p>
        @endif
        <form method="POST" action="{{ route('subscription.portal') }}" target="_blank" rel="noopener">
            @csrf
            <input type="hidden" name="target" value="invoices">
            <button type="submit" class="{{ $linkButton }}">{{ __('subscription.invoices') }}</button>
        </form>
        @break

    @case(\App\Enums\PremiumStanding::PastDue)
        <form method="POST" action="{{ route('subscription.portal') }}" target="_blank" rel="noopener" data-subscription-actions="past_due">
            @csrf
            <input type="hidden" name="target" value="payment_method">
            <button type="submit" class="{{ $primaryButton }}">{{ __('subscription.update_card') }}</button>
        </form>
        <form method="POST" action="{{ route('subscription.portal') }}" target="_blank" rel="noopener">
            @csrf
            <input type="hidden" name="target" value="invoices">
            <button type="submit" class="{{ $linkButton }}">{{ __('subscription.invoices') }}</button>
        </form>
        @break
@endswitch

{{-- The piggy bank an invite is for (#576): its name, type and what everyone saves in. No balance before joining. --}}
@php
    $currencyName = \App\Helpers\CurrencyHelper::name($piggyBank->currency).' ('.$piggyBank->currency.')';
@endphp
<div class="rounded-xl border border-gray-200 bg-gray-50 p-4">
    <div class="flex flex-wrap items-center gap-2">
        <p class="text-base font-semibold text-gray-900 break-words">{{ $piggyBank->name }}</p>
        <x-piggy-bank-type-badge :type="$piggyBank->type" />
    </div>
    <p class="mt-1 text-sm text-gray-600">
        @if($piggyBank->hasTarget())
            {{ __('join_target_and_currency', ['amount' => \App\Helpers\MoneyFormatHelper::format($piggyBank->current_goal, $piggyBank->currency), 'currency' => $currencyName]) }}
        @else
            {{ __('join_currency_only', ['currency' => $currencyName]) }}
        @endif
    </p>
</div>

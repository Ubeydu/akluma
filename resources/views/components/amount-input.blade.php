{{--
    A money amount field that only lets the saver type what the currency allows (#680): up to
    two decimals, or whole numbers for a zero-decimal currency such as XOF. The server rules
    are CurrencyHelper::amountRules(); this only keeps impossible input out. What is kept and
    what is dropped is decided once, in resources/js/amount-input.js (#1139).

    data-decimals carries the choice so a page whose currency can change (the classic create
    form) can flip it without re-rendering: set data-decimals and inputmode on every
    [data-amount-input].
--}}
@props(['hasDecimals' => true, 'disabled' => false])

<input type="text"
       data-amount-input
       data-decimals="{{ $hasDecimals ? '1' : '0' }}"
       inputmode="{{ $hasDecimals ? 'decimal' : 'numeric' }}"
       maxlength="13"
       autocomplete="off"
       {{ $attributes->merge(['class' => 'border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-xs'.($disabled ? ' cursor-not-allowed opacity-60' : '')]) }}
       @disabled($disabled)
       oninput="window.aklumaAmount.field(this, this.dataset.decimals === '1')"
/>

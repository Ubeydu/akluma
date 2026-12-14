@php use App\Helpers\MoneyFormatHelper; @endphp

{{--
    One card per currency. Nothing here is ever added to another card: the app holds no
    exchange rates, so a cross-currency total would be meaningless.

    All three figures always render, including zeros. Showing only the non-empty ones made
    every card a different shape and left the reader to work out whether a missing line
    meant "nothing here" or "not checked". A zero is noise on an attention card, whose job
    is to prompt action, but it is part of the answer here, where the job is to say where
    the money sits. The three lines account for every ledger row in this currency.

    Each figure is labelled next to itself, because "money in active piggy banks" and
    "money in cancelled piggy banks" are different claims about different money.
--}}
<div class="p-5 border rounded-lg shadow-md bg-white">
    <span class="text-2xl font-bold text-gray-900">
        {{ MoneyFormatHelper::format($money['active'], $money['currency']) }}
    </span>

    <p class="text-xs text-gray-500 mt-1">{{ __('dashboard_money_active') }}</p>

    {{--
        Below the label rather than above it, so the amount and the line describing it stay
        adjacent on every card and the zero-decimal currencies do not read as a different
        layout from the rest.
    --}}
    <div class="text-sm text-gray-600 mt-1">
        {{ \App\Helpers\CurrencyHelper::name($money['currency']) }}
    </div>

    {{--
        Completed and cancelled piggy banks keep their money forever: marking a goal done
        writes only status and actual_completed_at, and cancelling writes only status and
        vault_id. Neither records a withdrawal, so this money is still there.
    --}}
    <div class="mt-3 pt-3 border-t space-y-1">
        <div class="flex items-center justify-between text-sm">
            <span class="text-gray-500">{{ __('dashboard_money_done') }}</span>
            <span class="text-gray-900">{{ MoneyFormatHelper::format($money['done'], $money['currency']) }}</span>
        </div>

        <div class="flex items-center justify-between text-sm">
            <span class="text-gray-500">{{ __('dashboard_money_cancelled') }}</span>
            <span class="text-gray-900">{{ MoneyFormatHelper::format($money['cancelled'], $money['currency']) }}</span>
        </div>
    </div>
</div>

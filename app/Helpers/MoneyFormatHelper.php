<?php

namespace App\Helpers;

use Brick\Money\Context\CustomContext;
use Brick\Money\Money;

class MoneyFormatHelper
{
    public static function format(?float $amount, string $currency): string
    {
        // If amount is null, default to 0
        $amount = $amount ?? 0.0;

        $decimalPlaces = CurrencyHelper::decimalPlaces($currency);

        $context = new CustomContext($decimalPlaces);

        try {
            return Money::of((string) $amount, CurrencyHelper::currency($currency), $context)
                ->formatToLocale(app()->getLocale());
        } catch (\Throwable $e) {
            \Log::error('Money formatting error', [
                'amount' => $amount,
                'currency' => $currency,
                'decimal_places' => $decimalPlaces,
                'error' => $e->getMessage(),
            ]);

            return $currency.' '.number_format($amount, $decimalPlaces);
        }
    }

    /**
     * The amount alone, locale-formatted with the currency's decimal places and no symbol
     * or code. For a place that already names the currency next to the figure, so that
     * "XOF" and ICU's "F CFA" never sit side by side.
     */
    public static function formatAmount(?float $amount, string $currency): string
    {
        $amount = $amount ?? 0.0;
        $decimalPlaces = CurrencyHelper::decimalPlaces($currency);

        $formatter = new \NumberFormatter(app()->getLocale(), \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, $decimalPlaces);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $decimalPlaces);

        return $formatter->format($amount);
    }
}

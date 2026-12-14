<?php

namespace App\Helpers;

use Brick\Math\BigNumber;
use Brick\Money\Currency;
use Brick\Money\CurrencyType;
use Brick\Money\Money;
use ResourceBundle;

/**
 * The one reader of config/currencies.php, the generated list of currencies a saver can pick
 * (#643). Everything that needs the list, a currency's decimals or its name comes through here.
 */
class CurrencyHelper
{
    /** @var array<string, Currency> */
    private static array $currencies = [];

    /** @var array<string, array<string, string>> */
    private static array $names = [];

    /**
     * Every code a saver can pick, in alphabetical order.
     *
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_keys(config('currencies'));
    }

    public static function exists(?string $currencyCode): bool
    {
        return $currencyCode !== null && config()->has("currencies.$currencyCode");
    }

    /**
     * The decimals the app uses for a currency, which can be fewer than ISO's (see the
     * generator). A code outside the list counts as having 2.
     */
    public static function decimalPlaces(?string $currencyCode): int
    {
        return self::exists($currencyCode) ? (int) config("currencies.$currencyCode.decimal_places") : 2;
    }

    public static function hasDecimalPlaces($currencyCode): bool
    {
        return self::decimalPlaces($currencyCode) > 0;
    }

    /**
     * The sentence telling a saver that the app takes fewer decimals than the currency
     * officially has (#643, Decision 11): whole units for SEK and the other currencies whose
     * cents are not used in cash, at most 2 decimals for KWD and the other 3-decimal
     * currencies. Null when nothing is cut, including JPY and XOF, which have no cents at all.
     */
    public static function decimalsNote(?string $currencyCode): ?string
    {
        if (! self::exists($currencyCode)
            || self::decimalPlaces($currencyCode) >= (int) config("currencies.$currencyCode.iso_decimal_places")) {
            return null;
        }

        return self::hasDecimalPlaces($currencyCode)
            ? __('currency_decimals_note_two')
            : __('currency_decimals_note_whole');
    }

    /**
     * The brick Currency for a code, built with the app's decimals rather than brick's ISO
     * ones, so a Money made from it rounds, stores and prints at the app's precision. brick
     * compares currencies by code only, so it mixes freely with brick's own instances. A code
     * outside the list falls back to brick's ISO data.
     */
    public static function currency(string $currencyCode): Currency
    {
        if (! self::exists($currencyCode)) {
            return Currency::of($currencyCode);
        }

        return self::$currencies[$currencyCode] ??= new Currency(
            $currencyCode,
            config("currencies.$currencyCode.numeric_code"),
            config("currencies.$currencyCode.english_name"),
            self::decimalPlaces($currencyCode),
            CurrencyType::IsoCurrent,
        );
    }

    /**
     * Money::of() at the app's decimals. Use this, or pass currency() to Money::of(), instead of
     * a bare currency code, which would take brick's ISO decimals.
     */
    public static function money(BigNumber|int|string $amount, string $currencyCode): Money
    {
        return Money::of($amount, self::currency($currencyCode));
    }

    /**
     * The currency's name in the given locale (the app's by default) from ICU, falling back to
     * the English name stored in the list when ICU has none, and to the code itself for a code
     * outside the list.
     */
    public static function name(string $currencyCode, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        if (! isset(self::$names[$locale][$currencyCode])) {
            $name = ResourceBundle::create($locale, 'ICUDATA-curr')['Currencies'][$currencyCode][1] ?? null;

            self::$names[$locale][$currencyCode] = is_string($name) && $name !== ''
                ? $name
                : config("currencies.$currencyCode.english_name", $currencyCode);
        }

        return self::$names[$locale][$currencyCode];
    }

    /**
     * Validation rules for a money amount a user types, at the precision of the currency.
     *
     * At least one cent (or one whole unit), at most two decimals, and none for a
     * zero-decimal currency such as XOF. Used by the add and take-out form on both detail
     * pages and by the classic target (#594). The caller adds 'required' or 'nullable'.
     *
     * $allowZero accepts 0 as well, for a figure that is a balance and not a money move:
     * the account balance typed into Match my bank (#1024).
     *
     * Other amount fields in the app deliberately take different shapes (the
     * enter-saving-amount step 3 accepts "5000.00" for XOF, marking an instalment saved uses
     * 'integer'), so they do not use this.
     *
     * @return array<int, string>
     */
    public static function amountRules(?string $currencyCode, bool $allowZero = false): array
    {
        $hasDecimals = self::hasDecimalPlaces($currencyCode);
        $minimum = $hasDecimals ? '0.01' : '1';

        return [
            'numeric',
            'min:'.($allowZero ? '0' : $minimum),
            'regex:'.($hasDecimals ? '/^\d{1,10}(\.\d{1,2})?$/' : '/^\d{1,10}$/'),
        ];
    }
}

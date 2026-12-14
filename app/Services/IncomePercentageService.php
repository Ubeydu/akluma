<?php

namespace App\Services;

use App\Helpers\CurrencyHelper;
use App\Models\User;
use App\Models\UserIncome;

/**
 * Reads a saving amount as a share of the income the user declared for the same currency
 * and the same period.
 *
 * Income is never converted between periods: a weekly amount is compared only with a
 * weekly income, and a daily amount with nothing, because no daily income exists. Nothing
 * here is stored anywhere; every figure is computed in the request that renders it.
 * See dev-notes/codebase-notes/income-share-period-matching.md.
 */
class IncomePercentageService
{
    /**
     * The periods an income can be declared for. Deliberately excludes days.
     *
     * @var list<string>
     */
    public const PERIODS = ['weeks', 'months', 'years'];

    /**
     * The declared income for this currency and period, or null when no row matches.
     *
     * Reads the loaded relation, so a page pays one query however many times it asks.
     */
    public function incomeFor(User $user, string $currency, string $period): ?float
    {
        if (! in_array($period, self::PERIODS, true)) {
            return null;
        }

        $income = $user->incomes->first(
            fn (UserIncome $row) => $row->currency === $currency && $row->period === $period
        );

        return $income === null ? null : (float) $income->amount;
    }

    /**
     * The amount as a whole-number percentage of the income, uncapped. Null when the
     * income is not positive. A result of 0 means a positive share below one percent.
     */
    public function percent(float $amount, float $income): ?int
    {
        if ($income <= 0) {
            return null;
        }

        return (int) round($amount / $income * 100);
    }

    /**
     * The bare figure with the percent sign where the locale puts it, or the locale's
     * below-one form when the share rounded to zero.
     */
    public function percentText(int $percent): string
    {
        if ($percent === 0) {
            return __('income_percent_below_one');
        }

        return __('income_percent_value', ['percent' => $percent]);
    }

    /**
     * The label for label-and-value contexts, "Share of your weekly income", so the
     * period is printed in the label and never again in the value.
     */
    public function shareLabel(string $period): string
    {
        return __('income_share_label', ['period' => __("income_period_{$period}")]);
    }

    /**
     * The lookup and the division in one call. Null when no matching income exists.
     */
    public function shareFor(User $user, string $currency, string $period, float $amount): ?int
    {
        $income = $this->incomeFor($user, $currency, $period);

        if ($income === null) {
            return null;
        }

        return $this->percent($amount, $income);
    }

    /**
     * The sentence asking for the missing income, with the period and the currency named
     * and the profile page linked. Null for a daily period, since there is no daily income
     * to ask for, and for a currency outside the configured list, since the profile form
     * could not accept it.
     *
     * The returned string carries an anchor and is meant for an unescaped echo. The
     * currency is a config key and the anchor is built here, so no user input reaches it.
     */
    public function missingIncomeWarning(string $currency, string $period): ?string
    {
        if (! in_array($period, self::PERIODS, true)) {
            return null;
        }

        if (! CurrencyHelper::exists($currency)) {
            return null;
        }

        return __("income_share_missing_{$period}", [
            'currency' => $currency,
            'link' => $this->profileLink(),
        ]);
    }

    /**
     * The step-3 variant of the warning, naming every period whose option card renders
     * without a matching income row, joined with "and" because each entry lights up its
     * own card and all of them are wanted ("monthly and yearly", "weekly, monthly and
     * yearly"). The sentence has a one-period and a many-period key, since French needs
     * "votre revenu mensuel" but "vos revenus hebdomadaire et annuel"; English and Turkish
     * hold the same text in both, the paired-key convention the counted nouns use. Null
     * when nothing is missing or the currency is not in the configured list. Same
     * unescaped-echo contract as missingIncomeWarning().
     *
     * @param  list<string>  $periods
     */
    public function missingIncomePeriodsWarning(string $currency, array $periods): ?string
    {
        $periods = array_values(array_intersect(self::PERIODS, $periods));

        if ($periods === [] || ! CurrencyHelper::exists($currency)) {
            return null;
        }

        $adjectives = array_map(fn (string $period) => __("income_period_{$period}"), $periods);
        $last = array_pop($adjectives);
        $joined = $adjectives === [] ? $last : implode(', ', $adjectives).' '.__('income_share_and').' '.$last;
        $key = count($periods) === 1 ? 'income_share_missing_list_one' : 'income_share_missing_list_many';

        return __($key, [
            'periods' => $joined,
            'currency' => $currency,
            'link' => $this->profileLink(),
        ]);
    }

    /**
     * The highlighted anchor to the profile page that both warnings carry.
     */
    private function profileLink(): string
    {
        return '<a href="'.localizedRoute('localized.profile.edit').'" class="font-semibold underline">'
            .__('income_share_missing_link').'</a>';
    }
}

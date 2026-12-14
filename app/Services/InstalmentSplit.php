<?php

namespace App\Services;

use Brick\Math\RoundingMode;
use Brick\Money\Money;

/**
 * How a target is split into savings of a chosen amount without overshooting it (#1079).
 *
 * Every saving has the chosen amount except the last, which is what is left. A leftover
 * under 25% of the amount is added to the saving before it instead, unless that would leave
 * a single saving. Enter Amount creation and "Change Your Plan" (#573) share this rule; the
 * latter uses it through ScheduleRecalculationService::plan().
 */
final class InstalmentSplit
{
    /**
     * @param  int  $count  How many savings the plan has
     * @param  int  $regularCount  How many savings before the last one have the regular amount, always $count - 1
     */
    private function __construct(
        public readonly int $count,
        public readonly Money $regularAmount,
        public readonly int $regularCount,
        public readonly Money $lastAmount,
    ) {}

    /**
     * Both amounts must be positive and in the same currency and context, which is the case
     * for amounts built through CurrencyHelper::money().
     */
    public static function of(Money $target, Money $amount): self
    {
        $wholeSavings = $target->getAmount()
            ->dividedBy($amount->getAmount(), 0, RoundingMode::Up)
            ->toInt();

        $leftover = $target->minus($amount->multipliedBy($wholeSavings - 1));

        if ($leftover->isEqualTo($amount)) {
            return new self($wholeSavings, $amount, $wholeSavings - 1, $amount);
        }

        $isSmallLeftover = $leftover->getAmount()->multipliedBy(4)->isLessThan($amount->getAmount());

        if ($isSmallLeftover && $wholeSavings - 1 >= 2) {
            return new self($wholeSavings - 1, $amount, $wholeSavings - 2, $amount->plus($leftover));
        }

        return new self($wholeSavings, $amount, $wholeSavings - 1, $leftover);
    }

    /**
     * Whether every saving has the chosen amount, so a single plan line describes it.
     */
    public function isEven(): bool
    {
        return $this->lastAmount->isEqualTo($this->regularAmount);
    }

    /**
     * The sum of every saving, which equals the target.
     */
    public function total(): Money
    {
        return $this->regularAmount->multipliedBy($this->regularCount)->plus($this->lastAmount);
    }
}

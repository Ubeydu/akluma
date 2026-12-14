<?php

namespace App\Enums;

/**
 * Every feature whose tier is decided in config/features.php (#951). Moving a feature
 * between free and premium is a one-line change there; User::canUse() answers whether
 * someone may use it.
 */
enum Feature: string
{
    /** The Statistics page and its saved preferences (#657). */
    case Statistics = 'statistics';

    /** What your plans ask for, on the Statistics page and creation step 3 (#722). */
    case SavingLoad = 'saving_load';

    /** Inviting people into a classic piggy bank. Joining stays free (#576). */
    case SharedPiggyBankInvites = 'shared_piggy_bank_invites';

    /** A vault's finish date (#578). */
    case VaultFinishDate = 'vault_finish_date';

    /** Typing the real account balance so Akluma adds or takes out the difference (#1024). */
    case MatchMyBank = 'match_my_bank';

    /** Changing the goal of a scheduled piggy bank in "Change Your Plan". Changing the amount per saving stays free (#573). */
    case GoalChange = 'goal_change';

    public function tier(): FeatureTier
    {
        return FeatureTier::from(config("features.tiers.{$this->value}"));
    }

    public function isPremium(): bool
    {
        return $this->tier() === FeatureTier::Premium;
    }

    /**
     * The badge on a premium feature: "Early access" until launch, then "Premium".
     */
    public function badge(): string
    {
        return __(config('features.premium_enforced') ? 'feature_badge.premium' : 'feature_badge.early_access');
    }

    /**
     * Where a signed-in user finds the feature, for the Premium lists on Profile and in
     * the gift email (#984). Null for a feature with no page of its own.
     */
    public function url(?string $locale = null): ?string
    {
        return match ($this) {
            self::Statistics => localizedRoute('localized.statistics', [], $locale),
            self::SavingLoad => localizedRoute('localized.statistics', [], $locale).'#saving-load',
            self::SharedPiggyBankInvites, self::VaultFinishDate, self::MatchMyBank, self::GoalChange => null,
        };
    }

    /**
     * For a feature without a page, a short phrase saying where it is, or null.
     */
    public function whereToFind(?string $locale = null): ?string
    {
        return match ($this) {
            self::SharedPiggyBankInvites => __('premium_where.shared_piggy_bank_invites', [], $locale),
            self::MatchMyBank => __('premium_where.match_my_bank', [], $locale),
            self::GoalChange => __('premium_where.goal_change', [], $locale),
            default => null,
        };
    }

    /**
     * The sentence beside the badge, from features.{value}.early_access or .premium. Only a
     * feature that shows a badge needs the two keys.
     */
    public function note(): string
    {
        return __("features.{$this->value}.".(config('features.premium_enforced') ? 'premium' : 'early_access'));
    }

    /**
     * The confirming line a user with Premium reads instead of the note (#1031), from
     * features.{value}.included. Only a feature that shows a confirming line needs the key.
     */
    public function includedNote(): string
    {
        return __("features.{$this->value}.included");
    }
}

<?php

use App\Enums\Feature;
use App\Enums\FeatureTier;
use App\Models\User;

it('gives every feature a tier', function (Feature $feature) {
    expect(FeatureTier::tryFrom((string) config("features.tiers.{$feature->value}")))
        ->not->toBeNull("{$feature->name} has no tier in config/features.php");
})->with(Feature::cases());

it('lists no tier for a feature that does not exist', function () {
    $unknown = array_diff(array_keys(config('features.tiers')), array_column(Feature::cases(), 'value'));

    expect($unknown)->toBe([]);
});

it('keeps premium features open until the paid plan launches', function () {
    expect(config('features.premium_enforced'))->toBeFalse();
});

it('lets everyone use a free feature, before and after launch', function (bool $enforced) {
    config()->set('features.premium_enforced', $enforced);
    config()->set('features.tiers.statistics', 'free');

    expect(User::factory()->create()->canUse(Feature::Statistics))->toBeTrue();
})->with(['before launch' => false, 'after launch' => true]);

it('lets everyone use a premium feature before launch', function () {
    config()->set('features.premium_enforced', false);
    config()->set('features.tiers.statistics', 'premium');

    expect(User::factory()->create()->canUse(Feature::Statistics))->toBeTrue();
});

it('refuses a premium feature after launch to a user without premium', function () {
    config()->set('features.premium_enforced', true);
    config()->set('features.tiers.statistics', 'premium');

    $user = User::factory()->create(['is_admin' => true]);

    expect($user->hasPremium())->toBeFalse()
        ->and($user->canUse(Feature::Statistics))->toBeFalse();
});

it('lets a user with premium use a premium feature after launch', function () {
    config()->set('features.premium_enforced', true);
    config()->set('features.tiers.statistics', 'premium');

    $user = User::factory()->withPremium()->create();

    expect($user->canUse(Feature::Statistics))->toBeTrue();
});

it('names every premium feature in every language', function (Feature $feature, string $locale) {
    if (! $feature->isPremium()) {
        expect(true)->toBeTrue();

        return;
    }

    $key = "pricing.feature.{$feature->value}";

    expect(__($key, [], $locale))->not->toBe($key);
})->with(Feature::cases())->with(['en', 'fr', 'tr']);

it('lists Match my bank as a premium feature with a place to find it and no page of its own', function () {
    expect(Feature::MatchMyBank->isPremium())->toBeTrue()
        ->and(Feature::MatchMyBank->url('en'))->toBeNull()
        ->and(Feature::MatchMyBank->whereToFind('en'))->toBe("on each piggy bank's page and each vault's page")
        ->and(Feature::MatchMyBank->whereToFind('tr'))->toBe('her kumbaranın ve her kasanın sayfasında');
});

it('lists changing the goal as a premium feature with a place to find it and no page of its own', function () {
    expect(Feature::GoalChange->isPremium())->toBeTrue()
        ->and(Feature::GoalChange->url('en'))->toBeNull()
        ->and(Feature::GoalChange->whereToFind('en'))->toBe("on each Plan piggy bank's page")
        ->and(Feature::GoalChange->whereToFind('fr'))->toBe('sur la page de chaque tirelire avec plan')
        ->and(Feature::GoalChange->whereToFind('tr'))->toBe('her planlı kumbaranın sayfasında');
});

it('has a note for changing the goal in every state and language', function (string $locale, bool $enforced) {
    app()->setLocale($locale);
    config()->set('features.premium_enforced', $enforced);

    $key = 'features.goal_change.'.($enforced ? 'premium' : 'early_access');

    expect(Feature::GoalChange->note())->not->toBe($key)
        ->and(Feature::GoalChange->includedNote())->not->toBe('features.goal_change.included');
})->with(['en', 'fr', 'tr'])->with(['before launch' => false, 'after launch' => true]);

<?php

use App\Enums\Feature;
use App\Helpers\PremiumHelper;
use App\Models\PremiumGrant;
use App\Models\User;

/*
 * The Premium pieces by audience (#1031): the offer and the menu item show to guests and
 * users without Premium, the confirming line to users with Premium, and all of them only
 * while selling is on. Pages place these components; the rules are tested here once.
 */

beforeEach(fn () => app()->setLocale('en'));

function premiumComponentsRender(string $template, ?User $user): string
{
    if ($user) {
        test()->actingAs($user);
    }

    return (string) test()->blade($template);
}

dataset('offers', [
    'link' => ['<x-premium.offer weight="link" />', 'See Premium plans'],
    'button' => ['<x-premium.offer />', 'See Premium'],
    'strong' => ['<x-premium.offer weight="strong" />', 'Get Premium'],
    'menu, nav' => ['<x-premium.menu-item variant="nav" />', 'See plans'],
    'menu, responsive' => ['<x-premium.menu-item />', 'See plans'],
    'menu, plain' => ['<x-premium.menu-item variant="plain" class="px-3" />', '>Premium</span></a>'],
]);

it('offers Pricing to guests and free users behind data-purchase while selling is on', function (string $template, string $text) {
    config()->set('features.premium_enforced', true);

    foreach ([null, User::factory()->create()] as $user) {
        $html = premiumComponentsRender($template, $user);

        expect($html)->toContain($text)
            ->and($html)->toContain('data-purchase')
            ->and($html)->toContain('href="'.localizedRoute('localized.pricing').'"');
    }
})->with('offers');

it('offers nothing to a user with Premium', function (string $template) {
    config()->set('features.premium_enforced', true);

    expect(trim(premiumComponentsRender($template, User::factory()->withPremium()->create())))->toBe('');
})->with('offers');

it('offers nothing to anyone while selling is off', function (string $template) {
    expect(trim(premiumComponentsRender($template, null)))->toBe('')
        ->and(trim(premiumComponentsRender($template, User::factory()->create())))->toBe('');
})->with('offers');

it('reads the strong offer prices from the config the Pricing page uses', function () {
    config()->set('features.premium_enforced', true);
    config()->set('features.prices.USD', ['monthly' => '4.50', 'yearly' => '30.00']);

    $html = premiumComponentsRender('<x-premium.offer weight="strong" />', null);

    expect($html)->toContain('$4.50</span> a month, or $30.00 a year')
        ->and($html)->toContain('Cancel at any time. Full refund within 30 days.')
        ->and(PremiumHelper::prices()['USD'])->toBe(['monthly' => '$4.50', 'yearly' => '$30.00']);
});

it('confirms Premium to a user who has it, as a line or a chip, outside data-purchase', function () {
    config()->set('features.premium_enforced', true);
    $this->actingAs(User::factory()->withPremium()->create());

    $line = (string) $this->blade('<x-premium.included :feature="$feature" />', ['feature' => Feature::Statistics]);
    $chip = (string) $this->blade('<x-premium.included :feature="$feature" as="chip" />', ['feature' => Feature::SharedPiggyBankInvites]);

    expect($line)->toContain('Statistics is included in your Premium.')
        ->and($chip)->toContain('In your Premium')
        ->and($line.$chip)->not->toContain('data-purchase');
});

it('confirms nothing to guests, free users, while selling is off, or for a free feature', function () {
    $render = fn () => trim((string) $this->blade('<x-premium.included :feature="$feature" />', ['feature' => Feature::Statistics]));

    config()->set('features.premium_enforced', true);
    expect($render())->toBe('');

    $this->actingAs(User::factory()->create());
    expect($render())->toBe('');

    $this->actingAs(User::factory()->withPremium()->create());
    config()->set('features.premium_enforced', false);
    expect($render())->toBe('');

    config()->set('features.premium_enforced', true);
    config()->set('features.tiers.statistics', 'free');
    expect($render())->toBe('');
});

it('treats a user whose Premium ended as a free user', function () {
    config()->set('features.premium_enforced', true);
    $user = User::factory()->has(PremiumGrant::factory()->expired(), 'premiumGrants')->create();

    expect(PremiumHelper::offersTo($user))->toBeTrue()
        ->and(PremiumHelper::includes($user))->toBeFalse();
});

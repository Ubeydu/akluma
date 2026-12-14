<?php

use App\Models\User;

/*
 * The "Premium · See plans" item in every menu (#1031): in the app navigation after Create
 * Piggy Bank, in both guest headers after Statistics, once on desktop and once on mobile.
 * The guest headers' desktop bars show "Premium" without the pill, for lack of room.
 * The rules behind it are tested in PremiumComponentsTest; this checks it is placed.
 */

beforeEach(fn () => app()->setLocale('en'));

/**
 * Where each menu item's link opens: the Pricing links that carry data-purchase themselves.
 *
 * @return list<int>
 */
function premiumMenuItemStarts(string $content): array
{
    preg_match_all('#<a[^>]*href="'.preg_quote(localizedRoute('localized.pricing'), '#').'"[^>]*data-purchase#', $content, $matches, PREG_OFFSET_CAPTURE);

    return array_map(fn (array $match) => $match[1], $matches[0]);
}

/**
 * The text of the link just before the one starting at $itemStart.
 */
function premiumMenuPreviousLink(string $content, int $itemStart): string
{
    $previousEnd = strrpos(substr($content, 0, $itemStart), '</a>');
    $previousStart = strrpos(substr($content, 0, $previousEnd), '<a');

    return substr($content, $previousStart, $previousEnd - $previousStart);
}

dataset('menu pages', [
    'welcome header, guest' => ['/en', false, 1],
    'welcome header, signed in' => ['/en', true, 1],
    'guest header' => ['/en/pricing', false, 1],
    'app navigation, signed in' => ['/en/dashboard', true, 2],
]);

it('shows the Premium item on desktop and mobile to guests and free users while selling', function (string $path, bool $signedIn, int $pills) {
    config()->set('features.premium_enforced', true);
    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    $content = $this->get($path)->assertOk()->getContent();

    expect(premiumMenuItemStarts($content))->toHaveCount(2)
        ->and(substr_count($content, 'See plans'))->toBe($pills);
})->with('menu pages');

it('shows no Premium item to a user with Premium', function (string $path) {
    config()->set('features.premium_enforced', true);
    $this->actingAs(User::factory()->withPremium()->create());

    expect(premiumMenuItemStarts($this->get($path)->assertOk()->getContent()))->toBe([]);
})->with([
    'welcome header' => ['/en'],
    'app navigation' => ['/en/dashboard'],
]);

it('shows no Premium item while selling is off', function (string $path, bool $signedIn) {
    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    expect(premiumMenuItemStarts($this->get($path)->assertOk()->getContent()))->toBe([]);
})->with('menu pages');

it('places the item after Statistics in the guest headers and after Create Piggy Bank in the app navigation', function (string $path, string $before) {
    config()->set('features.premium_enforced', true);

    $content = $this->get($path)->assertOk()->getContent();
    $items = premiumMenuItemStarts($content);

    expect($items)->toHaveCount(2);
    foreach ($items as $itemStart) {
        expect(premiumMenuPreviousLink($content, $itemStart))->toContain($before);
    }
})->with([
    'welcome header' => ['/en', 'Statistics'],
    'guest header' => ['/en/pricing', 'Statistics'],
    'guest header, create flow' => ['/en/create-piggy-bank/choose-type', 'Statistics'],
]);

it('places the item after Create Piggy Bank in the app navigation, signed in and as a guest', function (bool $signedIn) {
    config()->set('features.premium_enforced', true);
    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    // Guest pages all use the guest header today; the app navigation's guest branch is rendered directly.
    $content = (string) $this->view('layouts.navigation');
    $items = premiumMenuItemStarts($content);

    expect($items)->toHaveCount(2)
        ->and(substr_count($content, 'See plans'))->toBe(2);
    foreach ($items as $itemStart) {
        expect(premiumMenuPreviousLink($content, $itemStart))->toContain('Create Piggy Bank');
    }
})->with(['signed in' => true, 'guest' => false]);

<?php

use App\Models\User;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

/**
 * Purchase elements are hidden from the first paint and shown only once activity-heartbeat.js
 * decides the page is in an ordinary browser (#986). The script cannot run in a feature test, so
 * these guard the wiring: every page head carries the hiding rule before anything else loads, and
 * the script still holds the reveal.
 */
it('hides purchase elements from the first paint on every kind of page', function (string $path, bool $signedIn) {
    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    $content = $this->get($path)->assertOk()->getContent();
    $rule = 'html:not(.akluma-browser) [data-purchase] { display: none !important; }';

    expect($content)->toContain($rule)
        ->and($content)->toContain('html:not(.akluma-browser) [data-purchase-href] {')
        ->and(strpos($content, $rule))->toBeLessThan(strpos($content, '<title>'));
})->with([
    'welcome page' => ['/en', false],
    'app layout, guest' => ['/en/pricing', false],
    'app layout, signed in' => ['/en/pricing', true],
    'guest layout' => ['/en/login', false],
]);

/**
 * Guards against a future link to the Pricing page that the Play app would show. A new file
 * that links it must mark the link with data-purchase or data-purchase-href, then join this list.
 * PricingSignInController only redirects back to Pricing after login; the link that reaches it
 * is on the Pricing page behind data-purchase (#985).
 */
it('links the pricing page only from files that hide the link inside the app', function () {
    $files = collect([
        ...File::allFiles(resource_path('views')),
        ...File::allFiles(app_path()),
    ])
        ->filter(fn (SplFileInfo $file) => str_contains($file->getContents(), 'localized.pricing') || str_contains($file->getContents(), 'pricing_url'))
        ->map(fn (SplFileInfo $file) => str_replace(base_path().'/', '', $file->getPathname()))
        ->sort()
        ->values()
        ->all();

    expect($files)->toBe([
        'app/Http/Controllers/PricingSignInController.php',
        'resources/views/components/footer.blade.php',
        'resources/views/components/premium/menu-item.blade.php',
        'resources/views/components/premium/offer.blade.php',
        'resources/views/legal/terms.blade.php',
        'resources/views/sitemap.blade.php',
    ]);
});

it('links the pricing page from translated text only through data-purchase-href', function (string $locale) {
    $strings = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

    $plainLinks = collect($strings)->filter(fn (string $text) => preg_match('#(?<!data-purchase-)href=":pricing_url"#', $text));

    expect($plainLinks->keys()->all())->toBe([]);
})->with(['en', 'tr', 'fr']);

it('reveals purchase elements only on a browser verdict in the heartbeat script', function () {
    $script = file_get_contents(resource_path('js/activity-heartbeat.js'));

    expect($script)->toContain('window.aklumaInBrowser = false;')
        ->and($script)->toContain("document.documentElement.classList.add('akluma-browser');")
        ->and($script)->toContain("querySelectorAll('[data-purchase-href]')")
        ->and($script)->toContain('link.href = link.dataset.purchaseHref;');
});

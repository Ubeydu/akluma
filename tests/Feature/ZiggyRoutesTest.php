<?php

use Illuminate\Support\Facades\Route;
use Tighten\Ziggy\Ziggy;

/**
 * Route names listed in the committed resources/js/ziggy.js.
 *
 * @return array<int, string>
 */
function committedZiggyRouteNames(): array
{
    $source = file_get_contents(resource_path('js/ziggy.js'));

    preg_match_all('/"([A-Za-z0-9._-]+)":\{"uri"/', $source, $matches);

    return $matches[1];
}

it('leaves boost routes out of the generated route list', function () {
    Route::post('_boost/example', fn () => '')->name('boost.example');
    Route::getRoutes()->refreshNameLookups();

    expect(Route::has('boost.example'))->toBeTrue()
        ->and(array_keys((new Ziggy)->toArray()['routes']))->not->toContain('boost.example');
});

it('ships no development package routes in ziggy.js', function () {
    $names = committedZiggyRouteNames();

    expect($names)->not->toBeEmpty()
        ->and(collect($names)->filter(fn (string $name) => str_starts_with($name, 'refine.') || str_starts_with($name, 'boost.')))
        ->toBeEmpty();
});

it('lists only routes the app still registers in ziggy.js', function () {
    $missing = collect(committedZiggyRouteNames())
        ->reject(fn (string $name) => Route::has($name))
        ->values()
        ->all();

    expect($missing)->toBe([]);
});

<?php

use App\Models\User;
use App\Services\LinkPreviewService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

use function Pest\Laravel\actingAs;

/**
 * LinkPreviewService::getPreviewData() returns null when the page behind a link cannot be
 * fetched (timeout, DNS error, 4xx or 5xx, bot protection). Until #656 two callers passed
 * that null into an array parameter, so a classic piggy bank created with such a link ended
 * in a 500, and a guest's stashed piggy bank was lost at registration or sign-in.
 *
 * Only the fetch is stubbed; the rest of the service runs for real.
 */
function stubLinkPreviewResult(?array $result): void
{
    test()->partialMock(LinkPreviewService::class, function ($mock) use ($result) {
        $mock->shouldReceive('getPreviewData')->andReturn($result);
    });
}

const UNFETCHABLE_LINK = 'https://unreachable.invalid/phone';

it('creates a classic piggy bank when its link preview cannot be fetched', function () {
    app()->setLocale('en');
    stubLinkPreviewResult(null);
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'New Phone',
            'currency' => 'USD',
            'link' => UNFETCHABLE_LINK,
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('piggy_banks', [
        'user_id' => $user->id,
        'type' => 'classic',
        'name' => 'New Phone',
        'link' => UNFETCHABLE_LINK,
        'preview_image' => 'images/piggy_banks/default_piggy_bank.png',
        'preview_url' => UNFETCHABLE_LINK,
    ]);
});

it('still stores a fetched link preview on a classic piggy bank', function () {
    app()->setLocale('en');
    stubLinkPreviewResult([
        'title' => 'Phone X',
        'description' => 'A phone',
        'image' => 'https://shop.example/phone.jpg',
        'url' => UNFETCHABLE_LINK,
    ]);
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'New Phone',
            'currency' => 'USD',
            'link' => UNFETCHABLE_LINK,
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('piggy_banks', [
        'user_id' => $user->id,
        'preview_image' => 'https://shop.example/phone.jpg',
        'preview_title' => 'Phone X',
        'preview_description' => 'A phone',
        'preview_url' => UNFETCHABLE_LINK,
    ]);
});

it('creates a stashed classic piggy bank at registration when its link preview cannot be fetched', function () {
    app()->setLocale('en');
    stubLinkPreviewResult(null);

    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Stashed Phone',
        'currency' => 'USD',
        'link' => UNFETCHABLE_LINK,
        'details' => null,
    ]]);

    $this->post('/en/register', [
        'name' => 'Test User',
        'email' => 'previewfallback@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => true,
        'privacy' => true,
    ])->assertRedirect();

    $user = User::where('email', 'previewfallback@example.com')->firstOrFail();

    $this->assertDatabaseHas('piggy_banks', [
        'user_id' => $user->id,
        'type' => 'classic',
        'name' => 'Stashed Phone',
        'link' => UNFETCHABLE_LINK,
        'preview_image' => 'images/piggy_banks/default_piggy_bank.png',
        'preview_url' => UNFETCHABLE_LINK,
    ]);
});

it('creates a stashed classic piggy bank at login when its link preview cannot be fetched', function () {
    app()->setLocale('en');
    stubLinkPreviewResult(null);
    $user = User::factory()->create();

    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Stashed Phone',
        'currency' => 'USD',
        'link' => UNFETCHABLE_LINK,
        'details' => null,
    ]]);

    $this->post('/en/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect();

    $this->assertDatabaseHas('piggy_banks', [
        'user_id' => $user->id,
        'type' => 'classic',
        'name' => 'Stashed Phone',
        'link' => UNFETCHABLE_LINK,
        'preview_image' => 'images/piggy_banks/default_piggy_bank.png',
        'preview_url' => UNFETCHABLE_LINK,
    ]);
});

it('creates a stashed classic piggy bank at Google sign-in when its link preview cannot be fetched', function () {
    stubLinkPreviewResult(null);

    $googleUser = new SocialiteUser;
    $googleUser->id = '555000111';
    $googleUser->name = 'Preview Guest';
    $googleUser->email = 'previewguest@example.com';
    $googleUser->map(['id' => '555000111', 'name' => 'Preview Guest', 'email' => 'previewguest@example.com']);

    $provider = $this->mock(Provider::class);
    $provider->shouldReceive('user')->andReturn($googleUser);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $this->withSession([
        'google_timezone' => 'Europe/Istanbul',
        'google_language' => 'en',
        'pending_classic_piggy_bank' => [
            'name' => 'Stashed Phone',
            'currency' => 'USD',
            'link' => UNFETCHABLE_LINK,
            'details' => null,
        ],
    ])->get(route('auth.google.callback'))->assertRedirect();

    $user = User::where('email', 'previewguest@example.com')->firstOrFail();

    $this->assertDatabaseHas('piggy_banks', [
        'user_id' => $user->id,
        'type' => 'classic',
        'name' => 'Stashed Phone',
        'link' => UNFETCHABLE_LINK,
        'preview_image' => 'images/piggy_banks/default_piggy_bank.png',
        'preview_url' => UNFETCHABLE_LINK,
    ]);
});

it('keeps the link in the scheduled step 2 preview when it cannot be fetched', function () {
    app()->setLocale('en');
    stubLinkPreviewResult(null);
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/step-2', [
            'name' => 'New Phone',
            'price_whole' => '1000',
            'price_cents' => '00',
            'currency' => 'EUR',
            'link' => UNFETCHABLE_LINK,
            'details' => '',
        ])
        ->assertOk();

    expect(session('pick_date_step1.preview'))->toBe([
        'title' => null,
        'description' => null,
        'image' => null,
        'url' => UNFETCHABLE_LINK,
    ]);
});

it('makes no request for a link preview, even to a loopback address (#457)', function () {
    $handler = new MockHandler([
        new Response(200, [], '<html><head><title>Internal page</title></head></html>'),
    ]);
    $service = new LinkPreviewService;
    (new ReflectionProperty($service, 'client'))
        ->setValue($service, new Client(['handler' => HandlerStack::create($handler)]));

    expect($service->getPreviewData('http://127.0.0.1:18765/'))->toBeNull()
        ->and($handler->count())->toBe(1);
});

it('answers the link preview endpoint with the default picture (#457)', function () {
    $this->postJson(route('create-piggy-bank.api.link-preview'), ['url' => 'http://127.0.0.1:18765/'])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'preview' => [
                'title' => null,
                'description' => null,
                'image' => url('/images/default_piggy_bank.png'),
                'url' => 'http://127.0.0.1:18765/',
            ],
        ]);
});

<?php

use App\Models\PiggyBank;
use App\Models\User;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

/*
 * The tier badge and its note (#951) on the Statistics page and the sharing card. The guest
 * Statistics page stays open after launch, so it shows the launched badge to anyone.
 */

beforeEach(fn () => app()->setLocale('en'));

function badgeTestSharingCard(): string
{
    $owner = User::factory()->create(['language' => 'en']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    return actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();
}

it('shows Early access and the free-for-now note on Statistics before launch', function () {
    get('/en/statistics')->assertOk()
        ->assertSee('Early access')
        ->assertSee("Statistics is a Premium feature. It's free for now. It will join Premium later.");
});

it('shows Premium and the launch note on Statistics after launch', function () {
    config()->set('features.premium_enforced', true);

    get('/en/statistics')->assertOk()
        ->assertSee('Statistics is a Premium feature.')
        ->assertDontSee('Early access')
        ->assertDontSee("It's free for now");
});

it('shows no badge on Statistics once it is free', function () {
    config()->set('features.tiers.statistics', 'free');

    get('/en/statistics')->assertOk()
        ->assertDontSee('Early access')
        ->assertDontSee('Statistics is a Premium feature');
});

it('shows Premium and the launch note on the sharing card after launch', function () {
    config()->set('features.premium_enforced', true);

    expect(badgeTestSharingCard())
        ->toContain(e("Inviting people is a Premium feature. Joining is free, so the people you invite don't need Premium."))
        ->not->toContain('Early access')
        ->not->toContain(e("It's free for now"));
});

it('shows no badge on the sharing card once invites are free', function () {
    config()->set('features.tiers.shared_piggy_bank_invites', 'free');

    $page = badgeTestSharingCard();

    // From the card onward: the money card above it carries Match my bank's own badge (#1024)
    expect($page)->toContain('id="sharing"')
        ->and(Str::after($page, 'id="sharing"'))
        ->not->toContain('Early access')
        ->not->toContain('Sharing is a Premium feature');
});

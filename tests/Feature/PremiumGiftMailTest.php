<?php

use App\Mail\PremiumGiftMail;
use App\Models\PremiumGrant;
use App\Models\User;
use App\Services\PremiumGrantService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;

/*
 * The gift email (#984): sent only when asked, in the user's language and timezone, with
 * the premium features from the catalogue and no purchase wording.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-03 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('emails the user in their language when the gift asks for it', function () {
    Mail::fake();
    $user = User::factory()->create(['language' => 'fr']);

    app(PremiumGrantService::class)->grantGift($user, now(), now()->addMonthNoOverflow(), 'x', notify: true);

    Mail::assertSent(PremiumGiftMail::class, fn (PremiumGiftMail $mail) => $mail->hasTo($user->email)
        && $mail->locale === 'fr'
        && $mail->endsAt->equalTo(now()->addMonthNoOverflow()));
});

it('sends nothing by default', function () {
    Mail::fake();

    app(PremiumGrantService::class)->grantGift(User::factory()->create(), now(), now()->addMonthNoOverflow(), 'x');

    Mail::assertNothingSent();
});

it('names the end of a following gift, not the running one', function () {
    Mail::fake();
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->create(['starts_at' => now()->subMonth(), 'ends_at' => now()->addMonth()]);

    app(PremiumGrantService::class)->grantGift($user, now()->addMonth(), now()->addMonths(2), 'x', notify: true);

    Mail::assertSent(PremiumGiftMail::class, fn (PremiumGiftMail $mail) => $mail->endsAt->equalTo(now()->addMonths(2)));
});

it('keeps the gift when the email fails', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('Postmark is down'));
    $user = User::factory()->create();

    app(PremiumGrantService::class)->grantGift($user, now(), now()->addMonthNoOverflow(), 'x', notify: true);

    expect($user->hasPremium())->toBeTrue();
});

it('writes the end date in the user\'s timezone and language, with links to the features', function (string $locale, string $subject, string $message, string $button) {
    $user = User::factory()->create(['name' => 'Ada', 'timezone' => 'Pacific/Auckland', 'language' => $locale]);

    (new PremiumGiftMail($user, Carbon::parse('2027-11-03 12:00:00', 'UTC')))
        ->locale($locale)
        ->assertHasSubject($subject)
        ->assertSeeInHtml($message, false)
        ->assertSeeInHtml($button)
        ->assertSeeInHtml("/{$locale}/", false)
        ->assertSeeInHtml('#saving-load', false)
        ->assertDontSeeInHtml('pricing')
        ->assertDontSeeInHtml('$');
})->with([
    'en' => ['en', 'A gift for you: Akluma Premium until 4 November 2027', 'It is yours until 4 November 2027.', 'Open Statistics'],
    'fr' => ['fr', 'Un cadeau pour vous : Akluma Premium jusqu\'au 4 novembre 2027', 'jusqu\'au 4 novembre 2027.', 'Ouvrir les statistiques'],
    'tr' => ['tr', 'Sana bir hediye: 4 Kasım 2027 tarihine kadar Akluma Premium', '4 Kasım 2027 tarihine kadar senin.', 'İstatistikleri aç'],
]);

it('lists the premium features, linking those with a page', function () {
    $user = User::factory()->create(['language' => 'en']);

    (new PremiumGiftMail($user, now()->addYear()))
        ->locale('en')
        ->assertSeeInOrderInHtml([
            'href="'.localizedRoute('localized.statistics', [], 'en').'"',
            'Statistics: the money you put in and took out each week, month and year</a>',
            'href="'.localizedRoute('localized.statistics', [], 'en').'#saving-load"',
            'Inviting people into a shared piggy bank, on each piggy bank\'s page',
        ], false);
});

it('follows a tier move without a code change', function () {
    config()->set('features.tiers.saving_load', 'free');
    $user = User::factory()->create(['language' => 'en']);

    (new PremiumGiftMail($user, now()->addYear()))
        ->locale('en')
        ->assertDontSeeInHtml('What your plans ask for this month');
});

it('says there is no end for a gift without one', function () {
    $user = User::factory()->create(['language' => 'en']);

    (new PremiumGiftMail($user, null))
        ->locale('en')
        ->assertHasSubject('A gift for you: Akluma Premium')
        ->assertSeeInHtml('as a gift, with no end date.')
        ->assertDontSeeInHtml('When it ends');
});

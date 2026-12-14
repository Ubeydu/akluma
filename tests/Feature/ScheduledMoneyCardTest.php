<?php

use App\Enums\ReplanMode;
use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ScheduleRecalculationService;

use function Pest\Laravel\actingAs;

/**
 * Guards #865: the scheduled money card's next-saving chip, and the #money-card-data figures
 * the schedule partial carries so the card, which sits outside that partial, stays current.
 */

/**
 * An active monthly scheduled piggy bank with one pending saving per amount, in date order.
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @param  array<int, float>  $amounts
 * @return array{0: User, 1: PiggyBank}
 */
function moneyCardPiggyBank(array $amounts, string $currency = 'EUR'): array
{
    $user = User::factory()->create(['language' => 'en']);
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'currency' => $currency,
        'selected_frequency' => 'months',
        'starting_amount' => 0,
        'final_total' => array_sum($amounts),
    ]);

    foreach (array_values($amounts) as $offset => $amount) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => now()->addMonths($offset + 1)->toDateString(),
            'status' => ScheduledSaving::STATUS_PENDING,
            'amount' => $amount,
            'archived' => false,
        ]);
    }

    return [$user, $piggyBank];
}

it('offers the next saving as the quick amount', function () {
    app()->setLocale('en');
    [$user, $piggyBank] = moneyCardPiggyBank([150, 200]);

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('+ '.MoneyFormatHelper::format(150, 'EUR').' next saving')
        ->getContent();

    expect($html)->toContain('data-next-saving-amount="150.00"')
        ->and($html)->toMatch('/id="money-card-chips"\s+x-show="mode === \'add\'"\s+class="flex flex-wrap gap-2 "/');
});

it('hides the quick amount when no saving is pending', function () {
    app()->setLocale('en');
    [$user, $piggyBank] = moneyCardPiggyBank([150]);
    $piggyBank->scheduledSavings()->update(['status' => ScheduledSaving::STATUS_SAVED]);

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertDontSee('+ '.MoneyFormatHelper::format(150, 'EUR').' next saving')
        ->getContent();

    expect($html)->toMatch('/id="money-card-chips"\s+x-show="mode === \'add\'"\s+class="flex flex-wrap gap-2 hidden"/');
});

it('has no quick amount on a finished piggy bank, even with savings still pending (#1139)', function (string $status) {
    app()->setLocale('en');
    [$user, $piggyBank] = moneyCardPiggyBank([150, 200]);
    $piggyBank->update(['status' => $status]);

    expect($piggyBank->fresh()->nextSavingChip())->toBeNull();

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertDontSee('+ '.MoneyFormatHelper::format(150, 'EUR').' next saving')
        ->getContent();

    expect($html)->toMatch('/id="money-card-chips"\s+x-show="mode === \'add\'"\s+class="flex flex-wrap gap-2 hidden"/')
        ->and($html)->toContain('data-chip-value=""')
        ->and($html)->toContain('data-chip-label=""');
})->with(['done', 'cancelled']);

it('keeps the quick amount on a paused piggy bank, which can be resumed', function () {
    app()->setLocale('en');
    [, $piggyBank] = moneyCardPiggyBank([150, 200]);
    $piggyBank->update(['status' => 'paused']);

    expect($piggyBank->fresh()->nextSavingChip())->toBe(['value' => '150.00', 'label' => '+ '.MoneyFormatHelper::format(150, 'EUR').' next saving']);
});

it('gives a zero-decimal currency a whole-number quick amount', function () {
    [, $piggyBank] = moneyCardPiggyBank([5000], 'JPY');

    expect($piggyBank->nextSavingChip()['value'])->toBe('5000');
});

it('carries the card figures in the schedule partial for the next saving still pending', function () {
    app()->setLocale('en');
    [$user, $piggyBank] = moneyCardPiggyBank([150, 200]);

    actingAs($user)
        ->patchJson('/en/scheduled-savings/'.$piggyBank->scheduledSavings()->where('saving_number', 1)->value('id'), [
            'piggy_bank_id' => $piggyBank->id,
            'status' => 'saved',
            'amount' => 150,
        ])
        ->assertOk();

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}/schedule")->assertOk()->getContent();

    expect($html)->toContain('data-total="'.MoneyFormatHelper::format(150, 'EUR').'"')
        ->and($html)->toContain('data-goal="'.MoneyFormatHelper::format(350, 'EUR').'"')
        ->and($html)->toContain('data-remaining="'.MoneyFormatHelper::format(200, 'EUR').'"')
        ->and($html)->toContain('data-chip-value="200.00"')
        ->and($html)->toContain('data-chip-label="+ '.MoneyFormatHelper::format(200, 'EUR').' next saving"')
        ->and($html)->toContain('data-percent="43"')
        ->and($html)->toContain('data-percent-text="43% saved"')
        ->and($html)->toContain('data-bar-class="bg-green-500 h-full rounded-full"');
});

it('draws one progress bar under the figures with the percentage under it (#584)', function () {
    app()->setLocale('en');
    [$user, $piggyBank] = moneyCardPiggyBank([150, 200]);
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $user->id,
        'type' => 'scheduled_add',
        'amount' => 150.00,
    ]);

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->getContent();
    $card = substr($html, strpos($html, 'id="manual-money-section"'), strpos($html, 'id="manual-money-form"') - strpos($html, 'id="manual-money-section"'));

    expect($card)->toMatch('/id="money-card-progress-fill"\s+class="bg-green-500 h-full rounded-full"\s+style="width: 43%"/')
        ->and($card)->toContain('id="money-card-progress-text" class="mt-1 text-sm text-indigo-700">43% saved</p>')
        ->and(substr_count($html, 'h-2.5 bg-gray-200'))->toBe(1)
        ->and(strpos($card, 'id="money-card-goal"'))->toBeLessThan(strpos($card, 'id="money-card-progress-fill"'));
});

it('colours the bar by status on the page and in the schedule partial (#584)', function (string $status, string $colour) {
    app()->setLocale('en');
    [$user, $piggyBank] = moneyCardPiggyBank([150, 200]);
    $piggyBank->update(['status' => $status]);

    $page = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->getContent();
    $partial = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}/schedule")->assertOk()->getContent();

    expect($page)->toMatch('/id="money-card-progress-fill"\s+class="'.$colour.' h-full rounded-full"/')
        ->and($partial)->toContain('data-bar-class="'.$colour.' h-full rounded-full"');
})->with([
    'active' => ['active', 'bg-green-500'],
    'paused' => ['paused', 'bg-yellow-500'],
    'done' => ['done', 'bg-blue-500'],
    'cancelled' => ['cancelled', 'bg-red-500'],
]);

it('shows a passed goal as a full bar and 100% (#584)', function () {
    app()->setLocale('en');
    [$user, $piggyBank] = moneyCardPiggyBank([150]);
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $user->id,
        'type' => 'manual_add',
        'amount' => 200.00,
    ]);

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->getContent();

    expect($html)->toContain('style="width: 100%"')
        ->and($html)->toContain('>100% saved</p>');
});

it('words the percentage under the bar in every locale (#584)', function (string $locale, string $expected, string $rendered) {
    expect(json_decode(file_get_contents(lang_path("$locale.json")), true)['progress_percent_saved'])->toBe($expected);

    app()->setLocale($locale);
    expect(__('progress_percent_saved', ['percent' => 60]))->toBe($rendered);
})->with([
    'en' => ['en', ':percent% saved', '60% saved'],
    'tr' => ['tr', '%:percent biriktirdin', '%60 biriktirdin'],
    'fr' => ['fr', ':percent % épargné', '60 % épargné'],
]);

it('leaves the total to the money card, out of the schedule header', function () {
    app()->setLocale('en');
    [$user, $piggyBank] = moneyCardPiggyBank([150]);

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}/schedule")
        ->assertOk()
        ->assertDontSee('Total Money You Saved');
});

it('resolves every money card copy key in every locale', function (string $locale) {
    $sources = file_get_contents(resource_path('views/piggy-banks/show.blade.php'))
        .file_get_contents(resource_path('views/partials/schedule.blade.php'))
        .file_get_contents(app_path('Models/PiggyBank.php'));

    preg_match_all("/__\('(money_card_[a-z_]+)'/", $sources, $matches);
    $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

    expect(array_unique($matches[1]))->toHaveCount(3);
    foreach (array_unique($matches[1]) as $key) {
        expect($strings)->toHaveKey($key);
    }
})->with(['en', 'tr', 'fr']);

it('shows the remaining amount with the goal under it (#897)', function () {
    app()->setLocale('en');
    [$user, $piggyBank] = moneyCardPiggyBank([150, 200]);

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->getContent();

    expect($html)->toContain('Goal <span id="money-card-goal"')
        ->and($html)->toMatch('/id="money-card-goal"[^>]*>'.preg_quote(MoneyFormatHelper::format(350, 'EUR'), '/').'</')
        ->and($html)->toMatch('/id="money-card-remaining"[^>]*>'.preg_quote(MoneyFormatHelper::format(350, 'EUR'), '/').'</')
        ->and($html)->toContain('id="money-card-extra-savings" class="ml-2 align-middle text-xs font-normal text-green-700 bg-green-50 px-2 py-1 rounded hidden"');
});

it('labels a changed goal in the summary as before (#897)', function (string $status, string $label) {
    app()->setLocale('en');
    [, $piggyBank] = moneyCardPiggyBank([150, 200]);
    $piggyBank->update(['uptodate_final_total' => 500, 'status' => $status]);

    expect($piggyBank->fresh()->goalLabel())->toBe($label);
})->with([
    'running' => ['active', 'Current Projected Total'],
    'done' => ['done', 'Updated Goal'],
    'cancelled' => ['cancelled', 'Updated Goal'],
]);

it('shows a passed goal as a negative remaining amount with the summary note (#897)', function () {
    app()->setLocale('en');
    [$user, $piggyBank] = moneyCardPiggyBank([150]);
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $user->id,
        'type' => 'manual_add',
        'amount' => 200.00,
    ]);

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->getContent();

    expect($html)->toMatch('/id="money-card-remaining">'.preg_quote(MoneyFormatHelper::format(-50, 'EUR'), '/').'</')
        ->and($html)->toContain('id="money-card-extra-savings" class="ml-2 align-middle text-xs font-normal text-green-700 bg-green-50 px-2 py-1 rounded inline-block"');
});

/**
 * The note under "Amount you first entered" explains a goal that creation rounded up. Once
 * the saver has changed the goal, rounding is no longer what explains the gap (#1139).
 */
it('explains a goal that was rounded up at creation', function () {
    [$user, $piggyBank] = moneyCardPiggyBank([150, 200]);
    $piggyBank->update(['price' => 300]);

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()
        ->assertSee('Amount you first entered')
        ->assertSee('Your plan can round this up to whole savings');
});

it('drops the rounding note after a goal change through Change Your Plan', function () {
    [$user, $piggyBank] = moneyCardPiggyBank([150, 200]);
    $piggyBank->update(['price' => 300]);

    actingAs($user);
    $service = app(ScheduleRecalculationService::class);
    $plan = $service->plan($piggyBank, ReplanMode::Goal, '500');
    $service->apply($piggyBank, ReplanMode::Goal, '500', $plan->fingerprint());

    expect((float) $piggyBank->fresh()->uptodate_final_total)->toBe(500.0);

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()
        ->assertSee('Amount you first entered')
        ->assertDontSee('Your plan can round this up to whole savings');
});

it('drops the rounding note after a skip lowered the goal to an amount still above the first one', function () {
    [$user, $piggyBank] = moneyCardPiggyBank([150, 200]);
    // What Skip's "Lower my goal" writes: the goal of 350 lowered to 320, above the 300 first entered
    $piggyBank->update(['price' => 300, 'uptodate_final_total' => 320]);

    actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()
        ->assertSee('Amount you first entered')
        ->assertDontSee('Your plan can round this up to whole savings');
});

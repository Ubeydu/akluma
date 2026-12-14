<?php

use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * How the optional classic target (#594) shows on the card and on the detail page. A
 * classic piggy bank without a target shows no bar at all. Assertions anchor on attribute
 * and text fragments, never whole tags, because a dev-mode tool injects data-source into
 * rendered elements (dev-notes/testing-reference.md).
 */

function classicTargetDisplayBank(User $user, ?float $target, float $saved): PiggyBank
{
    $factory = PiggyBank::factory()->for($user)->classic();
    $piggyBank = ($target === null ? $factory : $factory->withTarget($target))->create([
        'currency' => 'USD',
        'name' => 'Voyager',
    ]);

    if ($saved > 0) {
        $piggyBank->transactions()->create([
            'user_id' => $user->id,
            'type' => 'manual_add',
            'amount' => $saved,
        ]);
    }

    return $piggyBank;
}

it('shows no bar and no target on a classic piggy bank without one', function (string $page) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = classicTargetDisplayBank($user, null, 60.00);

    $url = $page === 'card' ? '/en/piggy-banks' : "/en/piggy-banks/$piggyBank->id";
    $html = actingAs($user)->get($url)->assertOk()->getContent();

    expect($html)->not->toContain(__('remaining_amount'))
        ->and($html)->not->toContain(__('You reached your goal!'));

    // The decorative rainbow bar went with #594: the type chip says "Classic" now, so a bar
    // only ever means progress towards a target
    expect($html)->not->toContain('from-pink-400')
        ->and($html)->not->toContain('style="width:');

    if ($page === 'card') {
        expect($html)->not->toContain(__('classic_target_edit_label'));
    }
})->with(['card', 'detail']);

it('shows progress, the target and what is left while below the target', function (string $page) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = classicTargetDisplayBank($user, 100.00, 60.00);

    $url = $page === 'card' ? '/en/piggy-banks' : "/en/piggy-banks/$piggyBank->id";
    $html = actingAs($user)->get($url)->assertOk()->getContent();

    expect($html)->toContain('style="width: 60%"')
        ->and($html)->toContain(__('classic_target_edit_label'))
        ->and($html)->toContain(MoneyFormatHelper::format(100.00, 'USD'))
        ->and($html)->toContain(MoneyFormatHelper::format(40.00, 'USD'))
        ->and($html)->not->toContain(__('You reached your goal!'));

    // The card says what is left under its bar (#584); the detail page keeps the labelled figure
    if ($page === 'card') {
        expect($html)->not->toContain('from-pink-400')
            ->and($html)->not->toContain(__('remaining_amount'))
            ->and($html)->toContain(__('dashboard_goals_left', ['amount' => MoneyFormatHelper::format(40.00, 'USD')]));
    } else {
        expect($html)->toContain(__('remaining_amount'));
    }
})->with(['card', 'detail']);

it('says the target is reached, and keeps the piggy bank active', function (string $page, float $saved, string $message) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = classicTargetDisplayBank($user, 100.00, $saved);

    $url = $page === 'card' ? '/en/piggy-banks' : "/en/piggy-banks/$piggyBank->id";
    $html = actingAs($user)->get($url)->assertOk()->getContent();

    // The detail page's top card keeps a hidden remaining block for the money-move swap (#683)
    expect($html)->toContain('style="width: 100%"')
        ->and($html)->toContain(__($message))
        ->and(substr_count($html, __('remaining_amount')))->toBe($page === 'detail' ? 1 : 0)
        ->and($piggyBank->fresh()->status)->toBe('active');

    if ($page === 'detail') {
        expect($html)->toContain('id="money-remaining-block" class="hidden"');
    }
})->with(['card', 'detail'])->with([
    'exactly at the target' => [100.00, 'You reached your goal!'],
    'past the target' => [130.00, 'You saved more than your goal!'],
]);

it('shows no target slot in the top card without a target', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = classicTargetDisplayBank($user, null, 60.00);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

    expect($html)->toContain('id="money-total"')
        ->and($html)->not->toContain('id="money-target-slot"');
});

it('shows what is left and the target next to the total in the top card', function (string $locale) {
    app()->setLocale($locale);
    $user = User::factory()->create(['language' => $locale]);
    $piggyBank = classicTargetDisplayBank($user, 100.00, 60.00);

    $html = actingAs($user)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
        ->assertOk()
        ->getContent();

    $slot = substr($html, strpos($html, 'id="money-target-slot"'), 2000);

    // Side by side when both fit, stacked on phones, and the card heading is gone to make room (#683)
    expect($html)->toContain('class="mb-4 flex flex-wrap gap-x-8 gap-y-4 sm:gap-x-12"')
        ->and($html)->not->toContain('classic_add_money_title');

    expect($slot)->toContain('id="money-remaining-block" class=""')
        ->and($slot)->toContain(__('remaining_amount'))
        ->and($slot)->toContain(MoneyFormatHelper::format(40.00, 'USD'))
        ->and($slot)->toContain(__('classic_target_amount_line', ['amount' => MoneyFormatHelper::format(100.00, 'USD')]))
        ->and($slot)->toContain('text-sm text-indigo-700 font-semibold hidden');
})->with(['en', 'fr', 'tr']);

it('shows the reached message and the target in the top card once the target is reached', function (float $saved, string $message) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = classicTargetDisplayBank($user, 100.00, $saved);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

    $slot = substr($html, strpos($html, 'id="money-target-slot"'), 2000);

    expect($slot)->toContain('id="money-remaining-block" class="hidden"')
        ->and($slot)->toContain(__($message))
        ->and($slot)->toContain(__('classic_target_amount_line', ['amount' => MoneyFormatHelper::format(100.00, 'USD')]));
})->with([
    'exactly at the target' => [100.00, 'You reached your goal!'],
    'past the target' => [130.00, 'You saved more than your goal!'],
]);

it('returns what the top card needs after a money move', function (?float $target, float $before, string $type, string $amount, ?float $remaining, ?string $message, ?int $percent) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = classicTargetDisplayBank($user, $target, $before);

    actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => $type,
            'amount' => $amount,
        ])
        ->assertSuccessful()
        ->assertJsonPath('new_remaining', $remaining === null ? null : MoneyFormatHelper::format($remaining, 'USD'))
        ->assertJsonPath('target_message', $message === null ? null : __($message))
        ->assertJsonPath('progress_percent', $percent)
        ->assertJsonPath('progress_text', $percent === null ? null : $percent.'% saved');
})->with([
    'deposit stays below the target' => [100.00, 60.00, 'manual_add', '10.00', 30.00, null, 70],
    'deposit stops just short of the target' => [100.00, 60.00, 'manual_add', '39.60', 0.40, null, 99],
    'deposit lands exactly on the target' => [100.00, 60.00, 'manual_add', '40.00', null, 'You reached your goal!', 100],
    'deposit jumps past the target' => [100.00, 60.00, 'manual_add', '70.00', null, 'You saved more than your goal!', 100],
    'take-out drops back below the target' => [100.00, 110.00, 'manual_withdraw', '30.00', 20.00, null, 80],
    'no target' => [null, 60.00, 'manual_add', '10.00', null, null, null],
]);

it('carries the target line in every locale', function (string $locale, string $expected) {
    expect(json_decode(file_get_contents(lang_path("$locale.json")), true)['classic_target_amount_line'])->toBe($expected);
})->with([
    'en' => ['en', 'Target amount: :amount'],
    'fr' => ['fr', 'Montant cible : :amount'],
    'tr' => ['tr', 'Hedef tutar: :amount'],
]);

it('refreshes the target lines with the financial summary after a money move, without a bar', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = classicTargetDisplayBank($user, 100.00, 25.00);

    // The summary keeps the target and what is left; the page's one bar is in the top card (#584)
    actingAs($user)
        ->get("/en/piggy-banks/$piggyBank->id/financial-summary")
        ->assertOk()
        ->assertSee(__('classic_target_edit_label'))
        ->assertSee(MoneyFormatHelper::format(100.00, 'USD'))
        ->assertSee(__('remaining_amount'))
        ->assertSee(MoneyFormatHelper::format(75.00, 'USD'))
        ->assertDontSee('style="width:', false)
        ->assertDontSee('h-2.5 bg-gray-200', false);
});

it('draws one bar in the top card under the figures, with the percentage under it (#584)', function (string $status, string $colour) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = classicTargetDisplayBank($user, 100.00, 25.00);
    $piggyBank->update(['status' => $status]);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();
    $card = substr($html, strpos($html, 'id="money-section"'), strpos($html, 'id="money-form"') - strpos($html, 'id="money-section"'));

    expect($card)->toMatch('/id="money-progress-fill"\s+class="'.$colour.' h-full rounded-full"\s+style="width: 25%"/')
        ->and($card)->toContain('id="money-progress-text" class="mt-1 text-sm text-indigo-700">25% saved</p>')
        ->and(strpos($card, 'id="money-target-slot"'))->toBeLessThan(strpos($card, 'id="money-progress-fill"'))
        ->and(substr_count($html, 'h-2.5 bg-gray-200'))->toBe(1)
        ->and(substr_count($html, 'style="width: 25%"'))->toBe(1);
})->with([
    'active' => ['active', 'bg-green-500'],
    'done' => ['done', 'bg-blue-500'],
    'cancelled' => ['cancelled', 'bg-red-500'],
]);

it('keeps the two figures of the top card as they were beside the bar (#584)', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = classicTargetDisplayBank($user, 100.00, 130.00);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();
    $card = substr($html, strpos($html, 'id="money-section"'), strpos($html, 'id="money-form"') - strpos($html, 'id="money-section"'));

    // Past the target: the reached sentence stays in the slot, the bar is full and reads 100%
    expect($card)->toContain('id="money-total"')
        ->and($card)->toContain(__('You saved more than your goal!'))
        ->and($card)->toContain('style="width: 100%"')
        ->and($card)->toContain('>100% saved</p>');
});

it('draws no bar in the top card without a target (#584)', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = classicTargetDisplayBank($user, null, 60.00);

    actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertDontSee('id="money-progress-fill"', false)
        ->assertDontSee('id="money-progress-text"', false)
        ->assertDontSee('% saved');
});

<?php

use App\Models\PiggyBank;
use App\Models\User;
use Illuminate\Support\Facades\Blade;

use function Pest\Laravel\actingAs;

/**
 * Guards #1139, Decision 11: every single-box amount field cleans what is typed through the
 * one function in resources/js/amount-input.js, and no view carries a copy of the filter.
 * What the function does to the typed text is JavaScript, which this suite cannot run; it is
 * checked by typing in a browser.
 */
it('hands the typed text to the shared function in every single-box amount field', function (string $view, string $call) {
    $source = file_get_contents(resource_path("views/$view"));

    expect($source)->toContain($call)
        ->and($source)->not->toContain('[^0-9')
        ->and($source)->not->toContain('Intl.NumberFormat');
})->with([
    'the shared component' => ['components/amount-input.blade.php', "window.aklumaAmount.field(this, this.dataset.decimals === '1')"],
    'add or take out, scheduled page' => ['piggy-banks/show.blade.php', "window.aklumaAmount.field(this, {{ \$currencyHasDecimals ? 'true' : 'false' }})"],
    'add or take out, classic page' => ['piggy-banks/show-classic.blade.php', "window.aklumaAmount.field(this, {{ \$currencyHasDecimals ? 'true' : 'false' }})"],
    'Match my bank' => ['partials/account-check-dialog.blade.php', 'window.aklumaAmount.field($event.target, hasDecimals)'],
]);

it('formats the Match my bank amounts through the shared formatter', function () {
    $source = file_get_contents(resource_path('views/partials/account-check-dialog.blade.php'));

    expect($source)->toContain('window.aklumaAmount.format(minor / 100, this.option.currency, this.option.has_decimals)')
        ->and($source)->toContain('window.aklumaAmount.clean(value, this.hasDecimals)');
});

it('offers the four amount functions to the page', function () {
    expect(file_get_contents(resource_path('js/app.js')))
        ->toContain('window.aklumaAmount = { clean: cleanAmount, field: cleanField, format: formatAmount, echo: amountEcho };');
});

it('renders the component with its decimals choice and the shared handler', function (bool $hasDecimals, string $decimals, string $inputmode) {
    $html = Blade::render('<x-amount-input name="amount" :has-decimals="$hasDecimals" />', ['hasDecimals' => $hasDecimals]);

    expect($html)->toContain('data-amount-input')
        ->and($html)->toContain('data-decimals="'.$decimals.'"')
        ->and($html)->toContain('inputmode="'.$inputmode.'"')
        ->and($html)->toContain('oninput="window.aklumaAmount.field(this, this.dataset.decimals === \'1\')"');
})->with([
    'a currency with decimals' => [true, '1', 'decimal'],
    'a currency without decimals' => [false, '0', 'numeric'],
]);

/**
 * Rule 5 of Decision 11: a field with no preview and no confirmation shows the understood
 * amount under it. The line is filled by resources/js/amount-input.js; these tests pin that
 * each of the three classic fields has one, with its currency.
 */
it('puts an echo line under the target and the reminder amount of the classic creation form', function () {
    $user = User::factory()->create(['currency' => 'EUR']);

    $html = actingAs($user)->get('/en/create-piggy-bank/classic')->assertOk()->getContent();

    expect($html)->toContain('<p data-amount-echo-for="classic_target" data-currency="EUR" class="mt-1 hidden text-base font-semibold text-blue-900" aria-live="polite"></p>')
        ->and($html)->toContain('<p data-amount-echo-for="classic_reminder_amount" data-currency="EUR" class="mt-1 hidden text-base font-semibold text-blue-900" aria-live="polite"></p>')
        ->and($html)->toContain('line.dataset.currency = currency.code;')
        ->and($html)->toContain("window.dispatchEvent(new Event('amount-echo-refresh'));");
});

it('puts an echo line under the target and the reminder amount of a classic piggy bank\'s settings', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create(['type' => 'classic', 'status' => 'active', 'currency' => 'JPY']);

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->getContent();

    expect($html)->toContain('data-amount-echo-for="classic_target" data-currency="JPY"')
        ->and($html)->toContain('data-amount-echo-for="classic_reminder_amount" data-currency="JPY"');
});

it('gives the Change Your Plan field no echo line, because its preview names the amount', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create(['type' => 'scheduled', 'status' => 'active']);

    $html = actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->getContent();

    expect($html)->toContain('id="replan-value"')
        ->and($html)->not->toContain('data-amount-echo-for');
});

it('starts the echo lines with the page', function () {
    expect(file_get_contents(resource_path('js/app.js')))->toContain('registerAmountEchoes();');
});

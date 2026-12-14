<?php

use App\Helpers\MoneyFormatHelper;
use App\Mail\AdminRetryAlert;
use App\Mail\SavingReminderMail;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Notifications\LocalizedResetPassword;
use App\Notifications\LocalizedVerifyEmail;

function createSavingWithMarkdownName(string $language): ScheduledSaving
{
    $user = User::factory()->create(['language' => $language]);

    $piggyBank = PiggyBank::factory()->active()->create([
        'user_id' => $user->id,
        'name' => '**Bold** _it_ [link](x) `code` | pipe',
    ]);

    return ScheduledSaving::create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'amount' => 100,
        'status' => 'pending',
        'saving_date' => now()->toDateString(),
        'archived' => false,
    ]);
}

test('saving reminder renders a piggy bank name with markdown characters', function (string $language) {
    $saving = createSavingWithMarkdownName($language);
    $piggyBank = $saving->piggyBank;

    $html = (new SavingReminderMail($piggyBank->user, $piggyBank, $saving))->render();

    expect($html)
        ->toContain(__('saving_reminder_title', [], $language))
        ->toContain(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], $language))
        ->toContain('Bold')
        ->toContain('link')
        ->toContain('code')
        ->toContain('pipe');
})->with(['en', 'tr', 'fr']);

test('saving reminder shows a formatted amount and date and points to Add Money', function (string $language) {
    $saving = createSavingWithMarkdownName($language);
    $piggyBank = $saving->piggyBank;

    $html = (new SavingReminderMail($piggyBank->user, $piggyBank, $saving))->render();

    expect($html)
        ->toContain(MoneyFormatHelper::format(100, $piggyBank->currency))
        ->toContain($saving->saving_date->locale($language)->translatedFormat(__('classic_reminder_date_format', [], $language)))
        ->not->toContain($saving->saving_date->toDateString())
        ->not->toContain('#1')
        ->not->toContain(__('manual_money_manual_title', [], $language))
        ->toContain(__('manual_add_money_button', [], $language))
        ->toContain(__('Saving Schedule', [], $language));
})->with(['en', 'tr', 'fr']);

test('admin retry alert renders a piggy bank name with markdown characters', function () {
    $saving = createSavingWithMarkdownName('en');

    $html = (new AdminRetryAlert($saving, 3))->render();

    expect($html)
        ->toContain((string) $saving->id)
        ->toContain('Bold')
        ->toContain('pipe');
});

test('admin retry alert renders as formatted markdown, not a code block', function () {
    $saving = createSavingWithMarkdownName('en');

    $html = (new AdminRetryAlert($saving, 3))->render();

    expect($html)
        ->not->toContain('<pre')
        ->toContain('3 times</strong>')
        ->not->toContain('**')
        ->toContain('<li')
        ->toContain($saving->saving_date->toDateString())
        ->not->toContain($saving->saving_date->toDateString().' 00:00:00');
});

test('password reset email renders its button and reset link', function (string $language) {
    $user = User::factory()->create(['language' => $language]);

    $html = (string) (new LocalizedResetPassword('reset-token-453'))->toMail($user)->render();

    expect($html)
        ->toContain(__('Reset Password', [], $language))
        ->toContain('reset-token-453');
})->with(['en', 'tr', 'fr']);

test('verify email renders its button and signed link', function (string $language) {
    $user = User::factory()->unverified()->create(['language' => $language]);
    app()->setLocale($language);

    $html = (string) (new LocalizedVerifyEmail)->toMail($user)->render();

    expect($html)
        ->toContain(__('Verify Email Address', [], $language))
        ->toContain('signature=');
})->with(['en', 'tr', 'fr']);

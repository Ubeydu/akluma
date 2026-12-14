<?php

use App\Mail\LoginCodeMail;
use App\Models\User;
use App\Notifications\LocalizedResetPassword;

test('the subject carries the spaced code in each language', function (string $locale, string $subject) {
    $mail = (new LoginCodeMail('482913', 'https://akluma.test/en/email-code/open?ticket=1'))->locale($locale);

    $mail->assertHasSubject($subject);
})->with([
    'en' => ['en', '482 913 is your code'],
    'tr' => ['tr', '482 913, giriş kodun'],
    'fr' => ['fr', '482 913 est votre code'],
]);

test('a code with a leading zero keeps it in the subject', function () {
    (new LoginCodeMail('012345', 'https://akluma.test/en/email-code/open?ticket=1'))->locale('en')->assertHasSubject('012 345 is your code');
});

test('the body shows the code unbroken, the title and the expiry in each language', function (string $locale, string $title, string $expiry) {
    $html = (new LoginCodeMail('482913', 'https://akluma.test/en/email-code/open?ticket=1'))->locale($locale)->render();

    expect($html)
        ->toContain('>482913</p>')
        ->not->toContain('482 913')
        ->toContain($title)
        ->toContain($expiry);
})->with([
    'en' => ['en', 'Here is your code', 'This code expires in 10 minutes.'],
    'tr' => ['tr', 'İşte kodun', 'Bu kod 10 dakika boyunca geçerli.'],
    'fr' => ['fr', 'Voici votre code', 'Ce code est valable 10 minutes.'],
]);

test('the email has a button to the code screen in each language', function (string $locale, string $label) {
    $html = (new LoginCodeMail('482913', 'https://akluma.test/en/email-code/open?ticket=1&signature=abc'))->locale($locale)->render();

    expect($html)
        ->toContain('href="https://akluma.test/en/email-code/open?ticket=1&amp;signature=abc"')
        ->toContain($label);
})->with([
    'en' => ['en', 'Enter your code'],
    'tr' => ['tr', 'Kodunu gir'],
    'fr' => ['fr', 'Saisir votre code'],
]);

test('the inbox preview is the preheader, placed before any visible text', function (string $locale, string $preheader) {
    $html = html_entity_decode((new LoginCodeMail('482913', 'https://akluma.test/en/email-code/open?ticket=1'))->locale($locale)->render(), ENT_QUOTES);

    $preheaderAt = strpos($html, $preheader);

    expect($preheaderAt)->not->toBeFalse()
        ->and($preheaderAt)->toBeLessThan(strpos($html, 'class="header"'))
        ->and($html)->toContain('display: none; max-height: 0; overflow: hidden; mso-hide: all;');
})->with([
    'en' => ['en', 'Type this code on the login screen. It works for 10 minutes.'],
    'tr' => ['tr', 'Bu kodu giriş ekranına yaz. 10 dakika geçerli.'],
    'fr' => ['fr', "Saisissez ce code sur l'écran de connexion. Il est valable 10 minutes."],
]);

test('the subject, preview and title no longer repeat the app name', function () {
    $mail = (new LoginCodeMail('482913', 'https://akluma.test/en/email-code/open?ticket=1'))->locale('en');

    expect($mail->render())->not->toContain('Your Akluma code')
        ->not->toContain('Enter this code in Akluma');
    $mail->assertDontSeeInHtml('is your Akluma code');
});

test('emails without a preheader render no hidden preview block', function () {
    $user = User::factory()->create(['language' => 'en']);

    $html = (string) (new LocalizedResetPassword('reset-token-592'))->toMail($user)->render();

    expect($html)->not->toContain('mso-hide: all');
});

test('rendering in another language leaves the request locale alone', function () {
    app()->setLocale('en');

    (new LoginCodeMail('482913', 'https://akluma.test/en/email-code/open?ticket=1'))->locale('tr')->render();

    expect(app()->getLocale())->toBe('en');
});

test('the email keys exist in every locale', function (string $key) {
    foreach (['en', 'tr', 'fr'] as $locale) {
        expect(json_decode(file_get_contents(base_path("lang/{$locale}.json")), true))->toHaveKey($key);
    }
})->with(['login_code_subject', 'login_code_preheader', 'login_code_title', 'login_code_intro', 'login_code_expiry', 'login_code_ignore']);

<?php

use App\Mail\ClassicReminderMail;
use App\Mail\ClassicReminderPausedMail;
use App\Mail\SavingReminderMail;
use App\Models\ClassicReminderSend;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\Email;

/*
 * The "Stop all reminder emails" page behind the signed link in every reminder email (#790).
 * CSRF verification is off in tests, so the CSRF exemption for the one-click POST is only
 * proven by a real request against the running app.
 */

function stopReminderEmailsUrl(User $user): string
{
    return URL::signedRoute('reminder-emails.stop', ['user' => $user->id]);
}

function emailRemindersOn(User $user): bool
{
    return (bool) ($user->fresh()->notification_preferences['email']['enabled'] ?? false);
}

it('shows the stop button in the user\'s language and changes nothing on a GET', function () {
    $user = User::factory()->create(['language' => 'fr']);

    $this->get(stopReminderEmailsUrl($user))
        ->assertOk()
        ->assertSee('Arrêter tous les e-mails de rappel')
        ->assertSee($user->email);

    expect(emailRemindersOn($user))->toBeTrue();
});

it('turns email reminders off on a POST and leaves the other channels alone', function () {
    $user = User::factory()->create(['language' => 'en']);
    $other = User::factory()->create(['language' => 'en']);
    $preferences = $user->notification_preferences;
    $preferences['sms']['enabled'] = true;
    $user->forceFill(['notification_preferences' => $preferences])->save();

    $this->post(stopReminderEmailsUrl($user))
        ->assertOk()
        ->assertSee('Reminder emails are off')
        ->assertSee('Receive notifications via email');

    expect(emailRemindersOn($user))->toBeFalse()
        ->and($user->fresh()->notification_preferences['sms']['enabled'])->toBeTrue()
        ->and(emailRemindersOn($other))->toBeTrue();
});

it('accepts the one-click unsubscribe POST that mail apps send', function () {
    $user = User::factory()->create(['language' => 'en']);

    $this->call('POST', stopReminderEmailsUrl($user), ['List-Unsubscribe' => 'One-Click'])
        ->assertOk();

    expect(emailRemindersOn($user))->toBeFalse();
});

it('shows the off state on a GET once reminders are off', function () {
    $user = User::factory()->create(['language' => 'tr']);
    $preferences = $user->notification_preferences;
    $preferences['email']['enabled'] = false;
    $user->forceFill(['notification_preferences' => $preferences])->save();

    $this->get(stopReminderEmailsUrl($user))
        ->assertOk()
        ->assertSee('Hatırlatma e-postaları kapalı')
        ->assertDontSee('Tüm hatırlatma e-postalarını durdur', false);
});

it('refuses a POST whose signature does not match the user', function () {
    $user = User::factory()->create(['language' => 'en']);
    $other = User::factory()->create(['language' => 'en']);

    $forged = str_replace("/stop/{$user->id}?", "/stop/{$other->id}?", stopReminderEmailsUrl($user));

    $this->post($forged)->assertForbidden();
    $this->post(route('reminder-emails.stop.confirm', ['user' => $other->id]))->assertForbidden();

    expect(emailRemindersOn($other))->toBeTrue();
});

it('shows a page that says where to turn reminders off when the link is damaged', function (string $damage) {
    $user = User::factory()->create(['language' => 'en']);

    $url = $damage === 'unsigned'
        ? route('reminder-emails.stop', ['user' => $user->id])
        : stopReminderEmailsUrl($user).'x';

    $this->get($url, ['Accept-Language' => 'en-GB,en;q=0.9'])
        ->assertOk()
        ->assertSee('This link no longer works')
        ->assertDontSee($user->email);

    expect(emailRemindersOn($user))->toBeTrue();
})->with(['unsigned', 'tampered']);

it('shows the damaged-link page when the user no longer exists', function () {
    $user = User::factory()->create(['language' => 'en']);
    $url = stopReminderEmailsUrl($user);
    $user->delete();

    $this->get($url, ['Accept-Language' => 'fr-FR,fr;q=0.9'])
        ->assertOk()
        ->assertSee('Ce lien ne fonctionne plus');
});

describe('the reminder emails', function () {
    /**
     * Send a mailable through the array mailer and return the Symfony message, so the
     * headers checked are the ones the transport hands to Postmark.
     */
    function sentReminderEmail(Mailable $mailable): Email
    {
        config(['mail.default' => 'array']);
        $transport = app('mail.manager')->mailer('array')->getSymfonyTransport();
        $transport->flush();

        Mail::to($mailable->user)->send($mailable->locale('en'));

        return $transport->messages()->sole()->getOriginalMessage();
    }

    it('carries the stop link and the one-click unsubscribe headers', function (string $kind) {
        $user = User::factory()->create(['language' => 'en']);

        if ($kind === 'scheduled') {
            $piggyBank = PiggyBank::factory()->for($user)->create(['currency' => 'EUR']);
            $saving = ScheduledSaving::factory()->create(['piggy_bank_id' => $piggyBank->id]);
            $mailable = new SavingReminderMail($user, $piggyBank, $saving);
        } elseif ($kind === 'paused') {
            $piggyBank = PiggyBank::factory()->for($user)->classic()->withClassicReminder('50.00', 'weeks', 5)->create(['currency' => 'EUR']);
            $mailable = new ClassicReminderPausedMail($user, $piggyBank, 12);
        } else {
            $piggyBank = PiggyBank::factory()->for($user)->classic()->withClassicReminder('50.00', 'weeks', 5)->create(['currency' => 'EUR']);
            $send = ClassicReminderSend::factory()->create(['piggy_bank_id' => $piggyBank->id, 'amount' => '50.00']);
            $mailable = new ClassicReminderMail($user, $piggyBank, $send);
        }

        $email = sentReminderEmail($mailable);
        $header = $email->getHeaders()->get('List-Unsubscribe')->getBodyAsString();
        $url = trim($header, '<>');

        expect($header)->toStartWith('<')->toEndWith('>')
            ->and($email->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString())->toBe('List-Unsubscribe=One-Click')
            ->and($email->getHtmlBody())->toContain('Stop all reminder emails')
            ->and($email->getHtmlBody())->toContain(e($url));

        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk();

        expect(emailRemindersOn($user))->toBeFalse();
    })->with(['scheduled', 'classic', 'paused']);
});

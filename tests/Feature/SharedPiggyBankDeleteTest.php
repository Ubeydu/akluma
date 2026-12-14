<?php

use App\Mail\SharedPiggyBankDeletedMail;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;
use App\Services\SharedPiggyBankService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

use function Pest\Laravel\actingAs;

/*
 * Deleting a shared piggy bank (#839). The owner can delete it in one step, and the delete
 * is made visible: the dialog lists every other person who loses it (current members, and
 * people who left with ledger rows in it) with what each put in, and offers the handover
 * while there is a member to take it over. After the delete each of those people gets one
 * email, in their own language, with their own put-in and taken-out totals.
 */

beforeEach(fn () => app()->setLocale('en'));

function sharedDeleteRow(PiggyBank $piggyBank, ?User $user, float $amount): void
{
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $user?->id,
        'type' => $amount > 0 ? 'manual_add' : 'manual_withdraw',
        'amount' => $amount,
    ]);
}

/**
 * Ayşe (owner) 300 in; Can 200 in, 100 out; Elif (joined second) nothing yet; Deniz left
 * after putting in 50; Barış left after putting in 20 and taking it out; a deleted
 * account's 150.
 *
 * @return array{owner: User, can: User, elif: User, deniz: User, baris: User, piggyBank: PiggyBank}
 */
function sharedDeleteSetup(): array
{
    $owner = User::factory()->create(['name' => 'Ayşe Demir']);
    $can = User::factory()->create(['name' => 'Can Yılmaz']);
    $elif = User::factory()->create(['name' => 'Elif Kaya']);
    $deniz = User::factory()->create(['name' => 'Deniz Ak']);
    $baris = User::factory()->create(['name' => 'Barış Er']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($can, $elif)->create(['name' => 'Summer house', 'currency' => 'EUR']);

    sharedDeleteRow($piggyBank, $owner, 300);
    sharedDeleteRow($piggyBank, $can, 200);
    sharedDeleteRow($piggyBank, $can, -100);
    sharedDeleteRow($piggyBank, $deniz, 50);
    sharedDeleteRow($piggyBank, $baris, 20);
    sharedDeleteRow($piggyBank, $baris, -20);
    sharedDeleteRow($piggyBank, null, 150);

    return compact('owner', 'can', 'elif', 'deniz', 'baris', 'piggyBank');
}

describe('who loses the piggy bank', function () {
    it('returns the members in join order, then the people who left by name, with their totals', function () {
        $setup = sharedDeleteSetup();

        $rows = app(SharedPiggyBankService::class)->deletionStakeholders($setup['piggyBank'])
            ->map(fn (array $row) => [$row['user']->id, $row['left'], $row['putIn'], $row['takenOut']]);

        expect($rows->all())->toBe([
            [$setup['can']->id, false, 200.0, 100.0],
            [$setup['elif']->id, false, 0.0, 0.0],
            [$setup['baris']->id, true, 20.0, 20.0],
            [$setup['deniz']->id, true, 50.0, 0.0],
        ]);
    });

    it('never returns the owner or a deleted account', function () {
        $setup = sharedDeleteSetup();

        $users = app(SharedPiggyBankService::class)->deletionStakeholders($setup['piggyBank'])->pluck('user');

        expect($users->pluck('id'))->not->toContain($setup['owner']->id)
            ->and($users)->toHaveCount(4)
            ->and($users->every(fn ($user) => $user instanceof User))->toBeTrue();
    });

    it('returns nobody for a piggy bank that was never shared', function () {
        $owner = User::factory()->create();
        $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();
        sharedDeleteRow($piggyBank, $owner, 300);

        expect(app(SharedPiggyBankService::class)->deletionStakeholders($piggyBank))->toBeEmpty();
    });

    it('returns nobody once everyone left without moving money', function () {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create();
        app(SharedPiggyBankService::class)->leave($piggyBank, $member);

        expect(app(SharedPiggyBankService::class)->deletionStakeholders($piggyBank->fresh()))->toBeEmpty();
    });

    it('keeps the totals of Who put in what unchanged', function () {
        $setup = sharedDeleteSetup();

        $rows = app(SharedPiggyBankService::class)->contributions($setup['piggyBank']);

        expect($rows->pluck('putIn')->all())->toBe([300.0, 200.0, 0.0, 20.0, 50.0, 150.0])
            ->and($rows->sum('putIn') - $rows->sum('takenOut'))->toBe((float) $setup['piggyBank']->balance);
    });
});

describe('the dialog on a shared piggy bank', function () {
    it('lists each member and each person who left with rows, with what they put in', function () {
        $setup = sharedDeleteSetup();

        actingAs($setup['owner'])
            ->get("/en/piggy-banks/{$setup['piggyBank']->id}")
            ->assertOk()
            ->assertSee('id="piggy-bank-delete-shared"', false)
            ->assertSeeInOrder([
                'It will also stop counting in your Statistics.',
                'Other people will lose this piggy bank too:',
                'Can Yılmaz put in €200.00.',
                'Elif Kaya has not put in money.',
                'Barış Er put in €20.00.',
                'Deniz Ak put in €50.00.',
                'Want Can Yılmaz to keep it?',
                'Type the name to confirm:',
            ])
            ->assertDontSee('Ayşe Demir put in')
            ->assertDontSee('Ayşe Demir has not put in');
    });

    it('offers the handover to the member who would take over, with a link to the sharing card', function () {
        $setup = sharedDeleteSetup();

        actingAs($setup['owner'])
            ->get("/en/piggy-banks/{$setup['piggyBank']->id}")
            ->assertSee('id="piggy-bank-delete-handover"', false)
            ->assertSee('Want Can Yılmaz to keep it? <a href="#sharing" @click="showConfirmDelete = false" class="font-semibold text-blue-700 underline">Leave instead</a> and it becomes theirs.', false)
            ->assertSee('<section id="sharing"', false);
    });

    it('shows no handover line when only people who left remain', function () {
        $owner = User::factory()->create();
        $member = User::factory()->create(['name' => 'Deniz Ak']);
        $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['currency' => 'EUR']);
        sharedDeleteRow($piggyBank, $member, 50);
        app(SharedPiggyBankService::class)->leave($piggyBank, $member);

        actingAs($owner)
            ->get("/en/piggy-banks/{$piggyBank->id}")
            ->assertOk()
            ->assertSee('Other people will lose this piggy bank too:')
            ->assertSee('Deniz Ak put in €50.00.')
            ->assertDontSee('id="piggy-bank-delete-handover"', false)
            ->assertDontSee('to keep it?');
    });

    it('shows the list on a shared piggy bank that is done or cancelled', function (string $status) {
        $setup = sharedDeleteSetup();
        $setup['piggyBank']->update(['status' => $status]);

        actingAs($setup['owner'])
            ->get("/en/piggy-banks/{$setup['piggyBank']->id}")
            ->assertOk()
            ->assertSee('Can Yılmaz put in €200.00.')
            ->assertSee('Want Can Yılmaz to keep it?');
    })->with(['done', 'cancelled']);

    it('shows no block on a classic piggy bank that was never shared', function () {
        $owner = User::factory()->create();
        $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();
        sharedDeleteRow($piggyBank, $owner, 300);

        actingAs($owner)
            ->get("/en/piggy-banks/{$piggyBank->id}")
            ->assertOk()
            ->assertSee('id="piggy-bank-delete"', false)
            ->assertDontSee('id="piggy-bank-delete-shared"', false)
            ->assertDontSee('Other people will lose this piggy bank too:');
    });

    it('shows no block on a scheduled piggy bank', function () {
        $owner = User::factory()->create();
        $piggyBank = PiggyBank::factory()->for($owner)->create();

        actingAs($owner)
            ->get("/en/piggy-banks/{$piggyBank->id}")
            ->assertOk()
            ->assertSee('id="piggy-bank-delete"', false)
            ->assertDontSee('id="piggy-bank-delete-shared"', false);
    });

    it('shows a member neither the section nor the list', function () {
        $setup = sharedDeleteSetup();

        actingAs($setup['can'])
            ->get("/en/piggy-banks/{$setup['piggyBank']->id}")
            ->assertOk()
            ->assertDontSee('id="piggy-bank-delete"', false)
            ->assertDontSee('Other people will lose this piggy bank too:');
    });

    it('escapes a name that carries markup', function () {
        $owner = User::factory()->create();
        $member = User::factory()->create(['name' => '<b>Can</b>']);
        $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create();

        actingAs($owner)
            ->get("/en/piggy-banks/{$piggyBank->id}")
            ->assertOk()
            ->assertSee('Want &lt;b&gt;Can&lt;/b&gt; to keep it?', false)
            ->assertDontSee('Want <b>Can</b> to keep it?', false);
    });

    it('shows the block in the page language', function (string $locale, string $slug, array $lines) {
        $setup = sharedDeleteSetup();
        $setup['owner']->update(['language' => $locale]);

        actingAs($setup['owner'])
            ->get("/{$locale}/{$slug}/{$setup['piggyBank']->id}")
            ->assertOk()
            ->assertSeeInOrder($lines);
    })->with([
        'tr' => ['tr', 'kumbaralarim', ['Bu kumbarayı başkaları da kaybedecek:', 'Can Yılmaz €200,00 koydu.', 'Elif Kaya para koymadı.', 'Kumbara Can Yılmaz adlı kişide kalsın mı?', 'Silmek yerine ayrıl']],
        'fr' => ['fr', 'mes-tirelires', ["D'autres personnes perdront aussi cette tirelire :", "Can Yılmaz a mis 200,00\u{a0}€.", "Elif Kaya n'a pas mis d'argent.", 'Vous voulez que Can Yılmaz la garde ?', 'Quittez-la plutôt']],
    ]);

    it('resolves every shared delete string in every locale, without an em dash', function (string $locale) {
        foreach (['piggy_bank_delete_shared_heading', 'piggy_bank_delete_shared_line_money', 'piggy_bank_delete_shared_line_empty', 'piggy_bank_delete_handover', 'piggy_bank_delete_handover_leave'] as $key) {
            expect(__($key, [], $locale))->not->toBe($key)->not->toContain('—');
        }

        expect(__('piggy_bank_delete_handover', ['name' => 'Can', 'leave' => 'LINK'], $locale))->toContain('Can')->toContain('LINK');
    })->with(['en', 'tr', 'fr']);
});

describe('the emails after a shared piggy bank is deleted', function () {
    function deleteSharedPiggyBank(User $owner, PiggyBank $piggyBank)
    {
        return actingAs($owner)->delete("/en/piggy-banks/{$piggyBank->id}", ['confirm_name' => $piggyBank->name]);
    }

    it('queues one email per person with a stake, each with their own totals, and none to the owner', function () {
        Mail::fake();
        $setup = sharedDeleteSetup();

        deleteSharedPiggyBank($setup['owner'], $setup['piggyBank'])->assertRedirect('/en/piggy-banks');

        expect(PiggyBank::find($setup['piggyBank']->id))->toBeNull();

        Mail::assertQueuedCount(4);
        Mail::assertNothingSent();

        foreach ([['can', 200.0, 100.0, false], ['elif', 0.0, 0.0, false], ['deniz', 50.0, 0.0, true], ['baris', 20.0, 20.0, true]] as [$who, $putIn, $takenOut, $left]) {
            Mail::assertQueued(SharedPiggyBankDeletedMail::class, fn (SharedPiggyBankDeletedMail $mail) => $mail->hasTo($setup[$who]->email)
                && $mail->recipientName === $setup[$who]->name
                && $mail->ownerName === 'Ayşe Demir'
                && $mail->piggyBankName === 'Summer house'
                && $mail->putIn === $putIn
                && $mail->takenOut === $takenOut
                && $mail->currency === 'EUR'
                && $mail->left === $left);
        }

        Mail::assertNotQueued(SharedPiggyBankDeletedMail::class, fn (SharedPiggyBankDeletedMail $mail) => $mail->hasTo($setup['owner']->email));
    });

    it('addresses each person once, and only them', function () {
        Mail::fake();
        $setup = sharedDeleteSetup();

        deleteSharedPiggyBank($setup['owner'], $setup['piggyBank']);

        Mail::assertQueued(SharedPiggyBankDeletedMail::class, fn (SharedPiggyBankDeletedMail $mail) => count($mail->to) === 1
            && $mail->cc === []
            && $mail->bcc === []);
        Mail::assertQueued(SharedPiggyBankDeletedMail::class, fn (SharedPiggyBankDeletedMail $mail) => $mail->hasTo($setup['can']->email), 1);
    });

    it('writes to each person in their own language', function () {
        Mail::fake();
        $setup = sharedDeleteSetup();
        $setup['can']->update(['language' => 'fr']);
        $setup['elif']->update(['language' => 'tr']);

        deleteSharedPiggyBank($setup['owner'], $setup['piggyBank']);

        foreach ([['can', 'fr'], ['elif', 'tr'], ['deniz', $setup['deniz']->language]] as [$who, $locale]) {
            Mail::assertQueued(SharedPiggyBankDeletedMail::class, fn (SharedPiggyBankDeletedMail $mail) => $mail->hasTo($setup[$who]->email)
                && $mail->locale === $locale);
        }
    });

    it('writes to a person whose reminder emails are switched off, and not to a suspended one', function () {
        Mail::fake();
        $setup = sharedDeleteSetup();
        $setup['can']->update(['notification_preferences' => ['email' => ['enabled' => false]]]);
        $setup['elif']->forceFill(['suspended_at' => now()])->save();

        expect($setup['elif']->fresh()->isSuspended())->toBeTrue();

        deleteSharedPiggyBank($setup['owner'], $setup['piggyBank'])->assertRedirect('/en/piggy-banks');

        Mail::assertQueuedCount(3);
        Mail::assertQueued(SharedPiggyBankDeletedMail::class, fn (SharedPiggyBankDeletedMail $mail) => $mail->hasTo($setup['can']->email));
        Mail::assertNotQueued(SharedPiggyBankDeletedMail::class, fn (SharedPiggyBankDeletedMail $mail) => $mail->hasTo($setup['elif']->email));
    });

    it('queues nothing for a piggy bank that was never shared', function (string $type) {
        Mail::fake();
        $owner = User::factory()->create();
        $piggyBank = PiggyBank::factory()->for($owner)->create(['type' => $type]);
        sharedDeleteRow($piggyBank, $owner, 300);

        deleteSharedPiggyBank($owner, $piggyBank)->assertRedirect('/en/piggy-banks');

        Mail::assertNothingQueued();
        Mail::assertNothingSent();
    })->with(['classic', 'scheduled']);

    it('queues nothing when the name is refused or the sender is not the owner', function () {
        Mail::fake();
        $setup = sharedDeleteSetup();

        actingAs($setup['owner'])->delete("/en/piggy-banks/{$setup['piggyBank']->id}", ['confirm_name' => 'wrong']);
        deleteSharedPiggyBank($setup['can'], $setup['piggyBank'])->assertForbidden();

        expect(PiggyBank::find($setup['piggyBank']->id))->not->toBeNull();

        Mail::assertNothingQueued();
    });

    it('is sent from the queue after the piggy bank is gone, without a failed job', function () {
        config(['queue.default' => 'database']);
        $setup = sharedDeleteSetup();

        deleteSharedPiggyBank($setup['owner'], $setup['piggyBank']);

        expect(DB::table('jobs')->count())->toBe(4);

        // One job per call: in a long test run the process is past the worker's memory
        // limit, and a worker that may take several jobs stops after the first
        foreach (range(1, 4) as $job) {
            Artisan::call('queue:work', ['--once' => true]);
        }

        $messages = app('mailer')->getSymfonyTransport()->messages();

        expect(DB::table('jobs')->count())->toBe(0)
            ->and(DB::table('failed_jobs')->count())->toBe(0)
            ->and($messages)->toHaveCount(4)
            ->and($messages->map(fn ($message) => $message->getOriginalMessage()->getTo()[0]->getAddress())->sort()->values()->all())
            ->toBe(collect(['can', 'elif', 'deniz', 'baris'])->map(fn ($who) => $setup[$who]->email)->sort()->values()->all());
    });

    it('says who deleted which piggy bank and what the person had put in and taken out', function (string $locale, string $subject, array $lines) {
        $mail = (new SharedPiggyBankDeletedMail('Can Yılmaz', 'Ayşe Demir', 'Summer house', 200.0, 100.0, 'EUR'))->locale($locale);

        $mail->assertHasSubject($subject);

        foreach ($lines as $line) {
            // The quotation marks reach the HTML as typed, so the line is compared unescaped
            $mail->assertSeeInHtml($line, false);
        }

        $mail->assertDontSeeInHtml('reminder-emails')
            ->assertDontSeeInHtml('—');
    })->with([
        'en' => ['en', 'Ayşe Demir deleted the shared piggy bank "Summer house"', [
            'Hello Can Yılmaz,',
            'Ayşe Demir deleted the shared piggy bank "Summer house". It is no longer in your Akluma account.',
            'You had put in €200.00 and taken out €100.00.',
            'The piggy bank and its history cannot be brought back. Your Statistics no longer count it.',
        ]],
        'tr' => ['tr', 'Ayşe Demir, "Summer house" adlı ortak kumbarayı sildi', [
            'Merhaba Can Yılmaz,',
            'Ayşe Demir, "Summer house" adlı ortak kumbarayı sildi. Kumbara artık Akluma hesabında yok.',
            'Bu kumbaraya €200,00 koymuş ve €100,00 çekmiştin.',
            'Kumbara ve kumbaranın geçmişi geri getirilemez. İstatistikler sayfan artık onu saymıyor.',
        ]],
        'fr' => ['fr', 'Ayşe Demir a supprimé la tirelire partagée « Summer house »', [
            'Bonjour Can Yılmaz,',
            'Ayşe Demir a supprimé la tirelire partagée « Summer house ». Elle n\'est plus dans votre compte Akluma.',
            "Vous y aviez mis 200,00\u{a0}€ et retiré 100,00\u{a0}€.",
            'La tirelire et son historique ne peuvent pas être récupérés. Vos Statistiques ne la comptent plus.',
        ]],
    ]);

    it('does not tell a person who had left that the piggy bank is gone from their account', function (string $locale, string $line, string $absent) {
        (new SharedPiggyBankDeletedMail('Deniz Ak', 'Ayşe Demir', 'Summer house', 50.0, 0.0, 'EUR', left: true))->locale($locale)
            ->assertSeeInHtml($line, false)
            ->assertDontSeeInHtml($absent, false);
    })->with([
        'en' => ['en', 'Ayşe Demir deleted the shared piggy bank "Summer house".', 'It is no longer in your Akluma account.'],
        'tr' => ['tr', 'Ayşe Demir, "Summer house" adlı ortak kumbarayı sildi.', 'Kumbara artık Akluma hesabında yok.'],
        'fr' => ['fr', 'Ayşe Demir a supprimé la tirelire partagée « Summer house ».', 'Elle n\'est plus dans votre compte Akluma.'],
    ]);

    it('writes zero totals for a member who never moved money', function () {
        (new SharedPiggyBankDeletedMail('Elif Kaya', 'Ayşe Demir', 'Summer house', 0.0, 0.0, 'EUR'))->locale('en')
            ->assertSeeInHtml('You had put in €0.00 and taken out €0.00.');
    });
});

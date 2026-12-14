<?php

use App\Models\ClassicReminderSend;
use App\Models\PiggyBank;
use App\Models\PiggyBankDeletion;
use App\Models\PiggyBankEvent;
use App\Models\PiggyBankInvite;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/*
 * The owner deletes a piggy bank for good, in any status (#839). The typed name must match
 * (case and spaces at either end ignored), the foreign keys remove everything that belongs
 * to the piggy bank, and one piggy_bank_deletions row with no link to the saver is left.
 * Anyone but the owner gets 403 whatever name they send.
 */

function deletePiggyBankRequest(User $user, PiggyBank $piggyBank, ?string $name = null, string $locale = 'en'): TestResponse
{
    $slug = ['en' => 'piggy-banks', 'tr' => 'kumbaralarim', 'fr' => 'mes-tirelires'][$locale];

    return actingAs($user)
        ->from("/{$locale}/{$slug}/{$piggyBank->id}")
        ->delete("/{$locale}/{$slug}/{$piggyBank->id}", ['confirm_name' => $name ?? $piggyBank->name]);
}

it('lets the owner delete in every status', function (string $type, string $status) {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->create(['type' => $type, 'status' => $status]);

    deletePiggyBankRequest($owner, $piggyBank)
        ->assertRedirect('/en/piggy-banks')
        ->assertSessionHas('success', 'Piggy bank deleted.');

    expect(PiggyBank::find($piggyBank->id))->toBeNull();

    expect(PiggyBankDeletion::sole())
        ->type->toBe($type)
        ->status_at_deletion->toBe($status);
})->with([
    'scheduled active' => ['scheduled', 'active'],
    'scheduled paused' => ['scheduled', 'paused'],
    'scheduled done' => ['scheduled', 'done'],
    'scheduled cancelled' => ['scheduled', 'cancelled'],
    'classic active' => ['classic', 'active'],
    'classic done' => ['classic', 'done'],
    'classic cancelled' => ['classic', 'cancelled'],
]);

it('removes everything that belongs to the piggy bank and nothing else', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();

    $build = function () use ($owner, $member): PiggyBank {
        $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create();
        $saving = ScheduledSaving::factory()->for($piggyBank)->create();
        PiggyBankTransaction::factory()->for($piggyBank)->create(['user_id' => $owner->id, 'scheduled_saving_id' => $saving->id]);
        PiggyBankTransaction::factory()->for($piggyBank)->create(['user_id' => $member->id]);
        ClassicReminderSend::factory()->for($piggyBank)->create();
        PiggyBankEvent::factory()->for($piggyBank)->create(['scheduled_saving_id' => $saving->id]);
        PiggyBankInvite::issue($piggyBank, $owner, null);

        return $piggyBank;
    };

    $deleted = $build();
    $kept = $build();

    deletePiggyBankRequest($owner, $deleted)->assertRedirect('/en/piggy-banks');

    $tables = ['scheduled_savings', 'piggy_bank_transactions', 'classic_reminder_sends', 'piggy_bank_events', 'piggy_bank_members', 'piggy_bank_invites'];

    foreach ($tables as $table) {
        expect(DB::table($table)->where('piggy_bank_id', $deleted->id)->count())->toBe(0, $table)
            ->and(DB::table($table)->where('piggy_bank_id', $kept->id)->count())->toBeGreaterThan(0, $table);
    }

    expect(PiggyBank::find($kept->id))->not->toBeNull()
        ->and(User::find($member->id))->not->toBeNull();
});

it('writes exactly one deletion row with no link to the saver', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create(['status' => 'cancelled']);

    deletePiggyBankRequest($owner, $piggyBank);

    expect(PiggyBankDeletion::count())->toBe(1)
        ->and(PiggyBankDeletion::sole())
        ->type->toBe('classic')
        ->status_at_deletion->toBe('cancelled')
        ->and(Schema::getColumnListing('piggy_bank_deletions'))
        ->toEqualCanonicalizing(['id', 'deleted_on', 'type', 'status_at_deletion', 'age_days']);
});

it('refuses a stranger with 403 whatever name is sent', function (?string $name) {
    $piggyBank = PiggyBank::factory()->for(User::factory())->create();

    deletePiggyBankRequest(User::factory()->create(), $piggyBank, $name)->assertForbidden();

    expect(PiggyBank::find($piggyBank->id))->not->toBeNull()
        ->and(PiggyBankDeletion::count())->toBe(0);
})->with([
    'the right name' => [null],
    'a wrong name' => ['something else'],
    'no name' => [''],
]);

it('refuses a member of a shared piggy bank with 403', function () {
    $member = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for(User::factory())->classic()->sharedWith($member)->create();

    deletePiggyBankRequest($member, $piggyBank)->assertForbidden();

    expect(PiggyBank::find($piggyBank->id))->not->toBeNull()
        ->and(PiggyBankDeletion::count())->toBe(0);
});

it('answers 404 for a piggy bank that does not exist', function () {
    actingAs(User::factory()->create())
        ->delete('/en/piggy-banks/999999', ['confirm_name' => 'x'])
        ->assertNotFound();
});

it('sends a guest to the login page', function () {
    $piggyBank = PiggyBank::factory()->for(User::factory())->create();

    $this->delete("/en/piggy-banks/{$piggyBank->id}", ['confirm_name' => $piggyBank->name])->assertRedirect();

    expect(PiggyBank::find($piggyBank->id))->not->toBeNull();
});

it('refuses a wrong name with the translated error and deletes nothing', function (string $locale, string $message) {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->create(['name' => 'Holiday in Japan']);

    deletePiggyBankRequest($owner, $piggyBank, 'Holiday in', $locale)
        ->assertRedirect()
        ->assertSessionHasErrors(['confirm_name' => $message]);

    expect(PiggyBank::find($piggyBank->id))->not->toBeNull()
        ->and(PiggyBankDeletion::count())->toBe(0);
})->with([
    'en' => ['en', 'The name does not match.'],
    'tr' => ['tr', 'İsim eşleşmiyor.'],
    'fr' => ['fr', 'Le nom ne correspond pas.'],
]);

it('gives the same error for a missing name and for a name that is not text', function (mixed $name) {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->create();

    actingAs($owner)
        ->from("/en/piggy-banks/{$piggyBank->id}")
        ->delete("/en/piggy-banks/{$piggyBank->id}", $name === null ? [] : ['confirm_name' => $name])
        ->assertSessionHasErrors(['confirm_name' => 'The name does not match.']);

    expect(PiggyBank::find($piggyBank->id))->not->toBeNull();
})->with([
    'missing' => [null],
    'empty' => [''],
    'an array' => [['Holiday']],
]);

it('ignores case, spaces at either end and which of the four letters i is typed', function (string $stored, string $typed) {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->create(['name' => $stored]);

    deletePiggyBankRequest($owner, $piggyBank, $typed)->assertRedirect('/en/piggy-banks');

    expect(PiggyBank::find($piggyBank->id))->toBeNull();
})->with([
    'lower case' => ['Holiday in Japan', 'holiday in japan'],
    'upper case' => ['Holiday in Japan', 'HOLIDAY IN JAPAN'],
    'spaces around' => ['Holiday in Japan', '  Holiday in Japan  '],
    'Turkish letters' => ['Çeyiz Parası', 'çeyiz parası'],
    'dotted capital İ typed as i' => ['İstanbul tatili', 'istanbul tatili'],
    'dotted capital İ typed in capitals' => ['İstanbul tatili', 'İSTANBUL TATİLİ'],
    'capital I typed as dotless ı' => ['IRMAK', 'ırmak'],
    'capital I typed as i' => ['Irmak', 'irmak'],
    'dotless ı typed as capital I' => ['ılık', 'ILIK'],
    'dotless ı typed as i' => ['Kış tatili', 'kiş tatili'],
]);

it('does not accept a name that differs inside', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->create(['name' => 'Holiday in Japan']);

    deletePiggyBankRequest($owner, $piggyBank, 'Holiday  in Japan')->assertSessionHasErrors('confirm_name');

    expect(PiggyBank::find($piggyBank->id))->not->toBeNull();
});

it('leaves the vault in place without the piggy bank', function () {
    $owner = User::factory()->create();
    $vault = Vault::factory()->for($owner)->create();
    $piggyBank = PiggyBank::factory()->for($owner)->create(['vault_id' => $vault->id]);
    $other = PiggyBank::factory()->for($owner)->create(['vault_id' => $vault->id]);

    deletePiggyBankRequest($owner, $piggyBank)->assertRedirect('/en/piggy-banks');

    expect(Vault::find($vault->id))->not->toBeNull()
        ->and($vault->piggyBanks()->pluck('id')->all())->toBe([$other->id]);
});

it('frees a place under the cap of active piggy banks', function () {
    $owner = User::factory()->create();
    $piggyBanks = PiggyBank::factory()->for($owner)->count(2)->create();

    deletePiggyBankRequest($owner, $piggyBanks->first());

    expect($owner->piggyBanks()->count())->toBe(1);
});

it('shows the flash on the list in the page language', function (string $locale, string $slug, string $message) {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->create();

    deletePiggyBankRequest($owner, $piggyBank, null, $locale)
        ->assertRedirect("/{$locale}/{$slug}")
        ->assertSessionHas('success', $message);
})->with([
    'en' => ['en', 'piggy-banks', 'Piggy bank deleted.'],
    'tr' => ['tr', 'kumbaralarim', 'Kumbara silindi.'],
    'fr' => ['fr', 'mes-tirelires', 'Tirelire supprimée.'],
]);

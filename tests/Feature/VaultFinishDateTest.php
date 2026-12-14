<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Models\Vault;

use function Pest\Laravel\actingAs;

/**
 * A vault's finish date is the latest final saving among its active scheduled piggy banks (#578).
 * Classic, paused, done and cancelled piggy banks are left out, and no qualifying saving means no date.
 */
function vaultWithOwner(): Vault
{
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    return Vault::factory()->for($user)->create();
}

/**
 * A scheduled piggy bank in the vault with one pending saving per date given.
 *
 * @param  array<int, string>  $pendingDates
 */
function scheduledPiggyBankIn(Vault $vault, array $pendingDates, string $status = 'active'): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $vault->user_id,
        'vault_id' => $vault->id,
        'type' => 'scheduled',
        'status' => $status,
    ]);

    foreach ($pendingDates as $index => $date) {
        ScheduledSaving::factory()->for($piggyBank)->create([
            'saving_number' => $index + 1,
            'saving_date' => $date,
        ]);
    }

    return $piggyBank;
}

it('returns the latest final saving across the active scheduled piggy banks', function () {
    $vault = vaultWithOwner();
    scheduledPiggyBankIn($vault, ['2027-01-10', '2027-02-10']);
    scheduledPiggyBankIn($vault, ['2027-01-15', '2027-05-15']);

    expect($vault->finishDate()->toDateString())->toBe('2027-05-15');
});

it('returns null for a vault with no piggy banks', function () {
    expect(vaultWithOwner()->finishDate())->toBeNull();
});

it('returns null for a vault holding only classic piggy banks', function () {
    $vault = vaultWithOwner();
    PiggyBank::factory()->classic()->create([
        'user_id' => $vault->user_id,
        'vault_id' => $vault->id,
    ]);

    expect($vault->finishDate())->toBeNull();
});

it('moves to the next date when the piggy bank holding the latest one is paused or cancelled', function (string $status) {
    $vault = vaultWithOwner();
    scheduledPiggyBankIn($vault, ['2027-03-01']);
    $latest = scheduledPiggyBankIn($vault, ['2027-09-01']);

    expect($vault->finishDate()->toDateString())->toBe('2027-09-01');

    $latest->update(['status' => $status]);

    expect($vault->finishDate()->toDateString())->toBe('2027-03-01');
})->with(['paused', 'cancelled']);

it('leaves out paused, done and cancelled piggy banks entirely', function (string $status) {
    $vault = vaultWithOwner();
    scheduledPiggyBankIn($vault, ['2027-09-01'], $status);

    expect($vault->finishDate())->toBeNull();
})->with(['paused', 'done', 'cancelled']);

it('ignores saved, skipped and archived savings', function () {
    $vault = vaultWithOwner();
    $piggyBank = scheduledPiggyBankIn($vault, ['2027-02-01']);

    ScheduledSaving::factory()->for($piggyBank)->saved()->create(['saving_number' => 2, 'saving_date' => '2027-06-01']);
    ScheduledSaving::factory()->for($piggyBank)->skipped()->create(['saving_number' => 3, 'saving_date' => '2027-07-01']);
    ScheduledSaving::factory()->for($piggyBank)->archived()->create(['saving_number' => 4, 'saving_date' => '2027-08-01']);

    expect($vault->finishDate()->toDateString())->toBe('2027-02-01');
});

it('ignores piggy banks in other vaults', function () {
    $vault = vaultWithOwner();
    $otherVault = Vault::factory()->for($vault->user)->create();
    scheduledPiggyBankIn($vault, ['2027-02-01']);
    scheduledPiggyBankIn($otherVault, ['2028-02-01']);

    expect($vault->finishDate()->toDateString())->toBe('2027-02-01');
});

it('shows the finish date on the vault page in each language', function (string $path, string $label, string $date) {
    $vault = vaultWithOwner();
    scheduledPiggyBankIn($vault, ['2027-01-10']);
    scheduledPiggyBankIn($vault, ['2027-05-15']);

    actingAs($vault->user)->get('/'.$path.'/'.$vault->id)
        ->assertOk()
        ->assertSee($label, false)
        ->assertSee($date);
})->with([
    'en' => ['en/vaults', 'Date you will reach all your goals', '15 May 2027'],
    'fr' => ['fr/coffres-forts', 'Date d&#039;atteinte de tous vos objectifs', '15 mai 2027'],
    'tr' => ['tr/kasalar', 'Tüm hedeflerine ulaşacağın tarih', '15 Mayıs 2027'],
]);

it('shows no finish date line on the vault page when no active scheduled piggy bank qualifies', function (string $contents) {
    $vault = vaultWithOwner();

    if ($contents === 'classic only') {
        PiggyBank::factory()->classic()->create(['user_id' => $vault->user_id, 'vault_id' => $vault->id]);
    }

    actingAs($vault->user)->get('/en/vaults/'.$vault->id)
        ->assertOk()
        ->assertDontSee('Date you will reach all your goals');
})->with(['empty', 'classic only']);

it('shows the finish date on the vault card in the vaults list', function () {
    $vault = vaultWithOwner();
    scheduledPiggyBankIn($vault, ['2027-05-15']);
    $classicVault = Vault::factory()->for($vault->user)->create();
    PiggyBank::factory()->classic()->create(['user_id' => $vault->user_id, 'vault_id' => $classicVault->id]);

    $response = actingAs($vault->user)->get('/en/vaults')->assertOk();

    expect(substr_count($response->getContent(), 'Date you will reach all your goals'))->toBe(1);
    $response->assertSee('15 May 2027');
});
